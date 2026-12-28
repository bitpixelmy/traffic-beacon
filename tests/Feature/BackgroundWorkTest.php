<?php

use Bitpixel\TrafficBeacon\JobReporter;
use Bitpixel\TrafficBeacon\ScheduleReporter;
use Bitpixel\TrafficBeacon\TrafficBeaconServiceProvider;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Queue\Jobs\FakeJob;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

/**
 * Boot the provider as it boots in a deployed site, with fresh reporters.
 */
function bootWorkInProduction(): void
{
    app()->forgetInstance(JobReporter::class);
    app()->forgetInstance(ScheduleReporter::class);
    app()->instance('env', 'production');
    (new TrafficBeaconServiceProvider(app()))->boot();
}

/**
 * A queued job as a worker sees it.
 */
function workerJob(string $class = 'App\\Jobs\\SendInvoice', int $waitedSeconds = 2, ?int $delay = null, int $attempts = 1): FakeJob
{
    return new class($class, $waitedSeconds, $delay, $attempts) extends FakeJob
    {
        public function __construct(private string $class, private int $waitedSeconds, private ?int $delay, private int $tries) {}

        public function attempts()
        {
            return $this->tries;
        }

        public function getRawBody()
        {
            return json_encode(['displayName' => $this->class, 'job' => 'Illuminate\\Queue\\CallQueuedHandler@call', 'createdAt' => time() - $this->waitedSeconds, 'delay' => $this->delay]);
        }

        public function getQueue()
        {
            return 'mail';
        }

        public function getConnectionName()
        {
            return 'redis';
        }
    };
}

/**
 * Run the scheduler as `php artisan schedule:run` does, which reports when the command
 * finishes (Artisan::call() doesn't raise that event).
 */
function runScheduler(): void
{
    Artisan::call('schedule:run');
    event(new CommandFinished('schedule:run', new ArrayInput([]), new NullOutput, 0));
}

/**
 * @return list<array<string, mixed>>
 */
function sentSchedules(): array
{
    return Http::recorded(fn (ClientRequest $request) => str_ends_with($request->url(), '/ingest/schedule'))
        ->map(fn (array $pair): array => $pair[0]->data())
        ->values()
        ->all();
}

beforeEach(function () {
    Http::fake(['dashboard.test/*' => Http::response(['accepted' => 1], 202)]);
});

it('counts the jobs a worker runs per job, queue and minute, and sends them when it stops', function () {
    bootWorkInProduction();

    $done = workerJob();
    event(new JobProcessing('redis', $done));
    event(new JobProcessed('redis', $done));

    $retried = workerJob();
    event(new JobProcessing('redis', $retried));
    event(new JobExceptionOccurred('redis', $retried, new RuntimeException('Timed out')));

    $failed = workerJob();
    event(new JobProcessing('redis', $failed));
    $failed->fail(new RuntimeException('Card declined'));
    event(new JobFailed('redis', $failed, new RuntimeException('Card declined')));

    event(new JobProcessing('sync', $sync = workerJob('App\\Jobs\\Inline')));
    event(new JobProcessed('sync', $sync));

    event(new WorkerStopping(0));

    Http::assertSent(function (ClientRequest $request): bool {
        $jobs = $request['jobs'];

        return $request->url() === 'https://dashboard.test/ingest/jobs'
            && $request->hasHeader('Authorization', 'Bearer bpx_test')
            && count($jobs) === 1
            && $jobs[0]['job'] === 'App\\Jobs\\SendInvoice'
            && $jobs[0]['queue'] === 'mail'
            && $jobs[0]['minute'] % 60 === 0
            && [$jobs[0]['processed'], $jobs[0]['released'], $jobs[0]['failed']] === [1, 1, 1]
            && $jobs[0]['wait_ms_max'] >= 2000;
    });
});

it('sends job counts between jobs at most once per flush interval', function () {
    bootWorkInProduction();
    $reporter = app(JobReporter::class);

    event(new JobProcessing('redis', $job = workerJob()));
    event(new JobProcessed('redis', $job));

    expect($reporter->flush())->toBe(0)->and($reporter->pending())->toHaveCount(1);

    $this->travel(6)->seconds();
    expect($reporter->flush(force: true))->toBe(1);
});

it('reports the schedule, each task\'s run and a failure when schedule:run ends', function () {
    $schedule = app(Schedule::class);
    $schedule->call(fn () => null)->everyMinute()->name('orders:sync');
    $schedule->call(fn () => throw new RuntimeException('Disk full'))->hourly()->name('backup:run');
    $schedule->call(fn () => null)->everyMinute()->environments('local')->name('local-only');
    bootWorkInProduction();
    $this->travelTo(now()->startOfHour());

    runScheduler();

    $reports = sentSchedules();
    $final = end($reports);
    // Each task's outcome, sent with the next task's start or when the scheduler ends.
    $runs = collect($reports)->flatMap(fn (array $report) => $report['runs'])
        ->reject(fn (array $run): bool => $run['status'] === 'started')
        ->keyBy(fn (array $run): string => collect($final['tasks'])->firstWhere('key', $run['key'])['name']);

    expect(collect($final['tasks'])->pluck('name')->all())->toBe(['orders:sync', 'backup:run'])
        ->and($final['tasks'][1])->toMatchArray(['expression' => '0 * * * *', 'timezone' => 'UTC', 'repeat_seconds' => null, 'background' => false])
        ->and($runs['orders:sync']['status'])->toBe('success')
        ->and($runs['backup:run'])->toMatchArray(['status' => 'failed', 'error' => 'RuntimeException: Disk full'])
        ->and(collect($reports)->flatMap(fn (array $report) => $report['runs'])->where('status', 'started'))->toHaveCount(2)
        ->and($final['scheduler']['maintenance'])->toBeFalse();
});

it('reports nothing about jobs or the schedule when turned off', function () {
    config()->set('traffic-beacon.track_jobs', false);
    config()->set('traffic-beacon.track_schedule', false);
    app(Schedule::class)->call(fn () => null)->everyMinute()->name('orders:sync');
    bootWorkInProduction();

    event(new JobProcessing('redis', $job = workerJob()));
    event(new JobProcessed('redis', $job));
    event(new WorkerStopping(0));
    runScheduler();

    Http::assertNothingSent();
});

it('counts a wait from when the job was due, never past what the dashboard accepts', function (int $age, ?int $delay, int $attempts, int $seconds) {
    bootWorkInProduction();

    event(new JobProcessing('redis', $job = workerJob('App\\Jobs\\Remind', $age, $delay, $attempts)));
    event(new JobProcessed('redis', $job));

    expect(app(JobReporter::class)->pending()[0]['wait_ms_max'] / 1000)->toBeGreaterThanOrEqual($seconds)->toBeLessThanOrEqual($seconds + 1);
})->with([
    'not delayed' => [30, null, 1, 30],
    'delayed an hour, then waited 5 seconds' => [3605, 3600, 1, 5],
    'delayed two days' => [172_800, 172_800, 1, 0],
    'stuck for two days' => [172_800, null, 1, 86_400],
    'a retry' => [600, null, 2, 0],
]);

it('counts a job that timed out and will be retried', function () {
    bootWorkInProduction();

    event(new JobProcessing('redis', $job = workerJob()));
    event(new JobTimedOut('redis', $job, 60));
    event(new WorkerStopping(0));

    expect(Http::recorded()->first()[0]['jobs'][0])->toMatchArray(['released' => 1, 'failed' => 0, 'processed' => 0]);
});

it('counts a job that timed out for the last time once, as failed', function () {
    bootWorkInProduction();

    event(new JobProcessing('redis', $job = workerJob()));
    $job->fail();
    event(new JobFailed('redis', $job, new RuntimeException('Timed out')));
    event(new JobTimedOut('redis', $job, 60));
    event(new WorkerStopping(0));

    expect(Http::recorded()->first()[0]['jobs'][0])->toMatchArray(['released' => 0, 'failed' => 1]);
});

it('does not hold up the tasks when the dashboard is down, and reports their runs later', function () {
    Http::swap(new Factory);
    $up = false;
    Http::fake(function () use (&$up) {
        return $up ? Http::response([], 202) : Http::failedConnection()();
    });
    $ran = 0;
    foreach (range(1, 5) as $number) {
        app(Schedule::class)->call(function () use (&$ran): void {
            $ran++;
        })->everyMinute()->name("task-{$number}");
    }
    bootWorkInProduction();

    runScheduler();
    expect($ran)->toBe(5)->and(Http::recorded()->count())->toBeLessThanOrEqual(1);

    $up = true;
    $this->travel(61)->seconds();
    app(ScheduleReporter::class)->flush();

    $runs = collect(sentSchedules())->flatMap(fn (array $report) => $report['runs']);
    expect($runs->where('status', 'success'))->toHaveCount(5)
        ->and($runs->where('status', 'started'))->toBeEmpty();
});

it('stops reporting starts once they have taken a second', function () {
    Http::swap(new Factory);
    Http::fake(function () {
        usleep(600_000);

        return Http::response([], 202);
    });
    foreach (range(1, 6) as $number) {
        app(Schedule::class)->call(fn () => null)->everyMinute()->name("task-{$number}");
    }
    bootWorkInProduction();

    runScheduler();

    // Two starts (1.2 seconds), then everything else at the end.
    $reports = sentSchedules();
    expect($reports)->toHaveCount(3)
        ->and(collect($reports)->flatMap(fn (array $report) => $report['runs'])->where('status', 'success'))->toHaveCount(6);
});

it('leaves a failed query\'s values out of a failed task\'s error', function () {
    app(Schedule::class)->call(fn () => throw new QueryException('mysql', 'select ?', ['jane@example.com'], new PDOException('Gone away')))->everyMinute()->name('sync');
    bootWorkInProduction();

    runScheduler();

    expect(json_encode(sentSchedules()))->toContain('Gone away')->not->toContain('jane@example.com');
});
