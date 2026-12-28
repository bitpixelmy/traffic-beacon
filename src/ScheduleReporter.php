<?php

namespace Bitpixel\TrafficBeacon;

use Bitpixel\TrafficBeacon\Support\DashboardClient;
use Bitpixel\TrafficBeacon\Support\Delivery;
use Bitpixel\TrafficBeacon\Support\ExceptionMessage;
use Bitpixel\TrafficBeacon\Support\Text;
use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Str;
use Throwable;

/**
 * Reports the site's scheduler to the dashboard's POST /ingest/schedule: that it ran,
 * the tasks in its schedule (name, cron expression, timezone), and how each task it
 * ran went, so the dashboard can tell a failed task, a missed one, or a scheduler that
 * stopped. Sent when a task starts (so a long task isn't taken for missed) and when
 * `schedule:run` ends; a task run in the background reports its exit code from
 * `schedule:finish`.
 *
 * A task repeating within the minute (everyFiveSeconds()) is reported once per
 * minute, with how many times it ran. Only the task's name, schedule, timings, exit
 * code and the failing exception's class and message are sent, never its output.
 *
 * Nothing here ever throws: reporting must never be able to break the scheduler.
 *
 * @phpstan-type Run array{key: string, status: string, started_at?: int, duration_ms?: int, exit_code?: int|null, runs?: int, error?: string|null}
 */
class ScheduleReporter
{
    /** The beacon's own flush task, which isn't the site's. */
    private const string OWN_TASK = 'traffic-beacon:flush';

    /**
     * Seconds one `schedule:run` may spend reporting that tasks started. Past that, a slow
     * dashboard would hold up the tasks, so the rest are only reported when it ends.
     */
    private const float START_SECONDS = 1.0;

    /**
     * @var array<string, Run>
     */
    private array $pending = [];

    /**
     * When each task under way started, by its key.
     *
     * @var array<string, float>
     */
    private array $started = [];

    private float $startSeconds = 0.0;

    private readonly DashboardClient $dashboard;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private readonly Application $app,
        private readonly array $config,
    ) {
        $this->dashboard = new DashboardClient($config);
    }

    public function enabled(): bool
    {
        return (bool) ($this->config['track_schedule'] ?? true) && $this->dashboard->configured();
    }

    public function starting(ScheduledTaskStarting $event): void
    {
        $this->guard(function () use ($event): void {
            if (! $this->tracks($event->task)) {
                return;
            }

            $key = $this->key($event->task);
            $this->started[$key] ??= microtime(true);

            // Reported straight away, so a task that runs long isn't taken for missed.
            if (! $event->task->isRepeatable()) {
                $this->pending[$key] = ['key' => $key, 'status' => 'started', 'started_at' => (int) $this->started[$key]];
                $this->reportStart();
            }
        });
    }

    public function finished(ScheduledTaskFinished $event): void
    {
        $this->guard(function () use ($event): void {
            // A background task reports its exit code later, from schedule:finish.
            if (! $this->tracks($event->task) || $event->task->runInBackground) {
                return;
            }

            $this->record($event->task, $event->task->exitCode === null || (int) $event->task->exitCode === 0 ? 'success' : 'failed', (int) round($event->runtime * 1000));
        });
    }

    public function failed(ScheduledTaskFailed $event): void
    {
        $this->guard(function () use ($event): void {
            if (! $this->tracks($event->task)) {
                return;
            }

            $key = $this->key($event->task);

            if (! isset($this->pending[$key]) || $this->pending[$key]['status'] === 'started') {
                $this->record($event->task, 'failed', null);
            }

            $this->pending[$key]['status'] = 'failed';
            $this->pending[$key]['error'] = Text::clean(class_basename(Text::className(get_class($event->exception))).': '.ExceptionMessage::for($event->exception), 1000);
        });
    }

    public function skipped(ScheduledTaskSkipped $event): void
    {
        $this->guard(function () use ($event): void {
            // The server that won the task reports its run.
            $reason = $event->reason ?? null;

            if (! $this->tracks($event->task) || ($reason instanceof \UnitEnum && $reason->name === 'RanOnAnotherServer')) {
                return;
            }

            $this->record($event->task, 'skipped', 0);
        });
    }

    public function backgroundFinished(ScheduledBackgroundTaskFinished $event): void
    {
        $this->guard(function () use ($event): void {
            if ($this->tracks($event->task)) {
                $key = $this->key($event->task);
                $this->pending[$key] = ['key' => $key, 'status' => 'finished', 'exit_code' => $event->task->exitCode === null ? null : (int) $event->task->exitCode];
            }
        });
    }

    /**
     * Send what's waiting, with the tasks in the schedule and that the scheduler ran. When
     * the dashboard can't take it now, the runs are kept on disk and sent later.
     */
    public function flush(bool $withSchedule = true): bool
    {
        // First what was kept, so a background task's start arrives before its end.
        $this->dashboard->resend();

        $payload = $this->payload($withSchedule);

        if ($payload === null) {
            return false;
        }

        $this->pending = [];

        // Without runs there is nothing worth sending late: it only says the scheduler ran.
        return ($payload['runs'] === []
            ? $this->dashboard->post('schedule', $payload)
            : $this->dashboard->deliver('schedule', $payload)) === Delivery::Sent;
    }

    /**
     * Send what's waiting before a task starts, unless that has already taken too long. Runs
     * that didn't get through are sent when `schedule:run` ends.
     */
    private function reportStart(): void
    {
        if ($this->startSeconds >= self::START_SECONDS || $this->dashboard->paused() || ($payload = $this->payload()) === null) {
            return;
        }

        $id = DashboardClient::newId();
        $began = microtime(true);
        $delivery = $this->dashboard->post('schedule', $payload, $id, timeout: 1);
        $this->startSeconds += microtime(true) - $began;

        $isStart = fn (array $run): bool => $run['status'] === 'started';

        if ($delivery !== Delivery::Later) {
            $this->pending = [];

            return;
        }

        // Finished runs are kept under the same ID, in case the dashboard did take them. The
        // starts stay, to be replaced by how those tasks went.
        $finished = array_filter($this->pending, fn (array $run): bool => ! $isStart($run));
        $this->pending = array_filter($this->pending, $isStart);

        if ($finished !== []) {
            $this->dashboard->keep('schedule', [...$payload, 'runs' => array_values($finished)], $id);
        }
    }

    /**
     * @return array{scheduler: array{timestamp: int, maintenance: bool}, tasks: list<array<string, mixed>>, runs: list<Run>}|null
     */
    private function payload(bool $withSchedule = true): ?array
    {
        try {
            return [
                'scheduler' => ['timestamp' => time(), 'maintenance' => $this->app->isDownForMaintenance()],
                'tasks' => $withSchedule ? $this->tasks() : [],
                'runs' => array_values($this->pending),
            ];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Runs waiting for the next send.
     *
     * @return list<Run>
     */
    public function pending(): array
    {
        return array_values($this->pending);
    }

    /**
     * The tasks in the schedule that run in this environment.
     *
     * @return list<array{key: string, name: string, expression: string, timezone: string, repeat_seconds: int|null, background: bool}>
     */
    public function tasks(): array
    {
        $tasks = [];

        foreach ($this->app->make(Schedule::class)->events() as $task) {
            if (! $this->tracks($task) || ! $task->runsInEnvironment($this->app->environment())) {
                continue;
            }

            $tasks[] = [
                'key' => $this->key($task),
                'name' => $this->name($task),
                'expression' => Str::limit((string) $task->expression, 100, ''),
                'timezone' => $this->timezone($task),
                'repeat_seconds' => $task->isRepeatable() ? (int) $task->repeatSeconds : null,
                'background' => (bool) $task->runInBackground,
            ];
        }

        return $tasks;
    }

    /**
     * @param  'success'|'failed'|'skipped'  $status
     */
    private function record(Event $task, string $status, ?int $durationMs): void
    {
        $key = $this->key($task);
        $startedAt = (int) ($this->started[$key] ?? time());
        unset($this->started[$key]);

        $previous = $this->pending[$key] ?? null;

        // Repeats within the minute add up into one run.
        if ($task->isRepeatable() && $previous !== null && $previous['status'] !== 'started') {
            $this->pending[$key]['runs'] = ($previous['runs'] ?? 1) + 1;
            $this->pending[$key]['duration_ms'] = ($previous['duration_ms'] ?? 0) + (int) $durationMs;

            if ($status === 'failed') {
                $this->pending[$key]['status'] = 'failed';
                $this->pending[$key]['exit_code'] = $task->exitCode === null ? null : (int) $task->exitCode;
            }

            return;
        }

        $this->pending[$key] = [
            'key' => $key,
            'status' => $status,
            'started_at' => $previous['started_at'] ?? $startedAt,
            'duration_ms' => (int) $durationMs,
            'exit_code' => $task->exitCode === null ? null : (int) $task->exitCode,
            'runs' => 1,
            'error' => null,
        ];
    }

    private function tracks(Event $task): bool
    {
        return $task->description !== self::OWN_TASK;
    }

    /**
     * The same task keeps its key while its name and schedule stay the same.
     */
    private function key(Event $task): string
    {
        return sha1($this->name($task).'|'.$task->expression.'|'.($task->isRepeatable() ? $task->repeatSeconds : ''));
    }

    /**
     * Its description, or the command without the PHP binary and artisan in front.
     */
    private function name(Event $task): string
    {
        $name = is_string($task->description) && $task->description !== ''
            ? $task->description
            : (string) preg_replace('/^.*?[\'"]?artisan[\'"]?\s+/', '', (string) $task->getSummaryForDisplay());

        return Str::limit(Text::clean(trim($name)) ?: 'Callback', 255, '');
    }

    private function timezone(Event $task): string
    {
        $timezone = $task->timezone ?? $this->app['config']->get('app.timezone', 'UTC');

        return $timezone instanceof \DateTimeZone ? $timezone->getName() : (string) $timezone;
    }

    private function guard(callable $callback): void
    {
        try {
            $callback();
        } catch (Throwable) {
            // Never let reporting break the scheduler.
        }
    }
}
