<?php

use Bitpixel\TrafficBeacon\Facades\TrafficBeacon;
use Bitpixel\TrafficBeacon\IssueReporter;
use Bitpixel\TrafficBeacon\Support\DashboardClient;
use Bitpixel\TrafficBeacon\Support\VisitedPath;
use Bitpixel\TrafficBeacon\TrafficBeaconServiceProvider;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Jobs\FakeJob;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ItemNotFoundException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Boot the provider as it boots in a deployed site, where the app isn't
 * running unit tests, with a fresh reporter.
 */
function bootReporterInProduction(): IssueReporter
{
    app()->forgetInstance(IssueReporter::class);
    // This package's root stands in for the site's, so paths come out relative.
    app()->setBasePath(dirname(__DIR__, 2));
    app()->instance('env', 'production');
    (new TrafficBeaconServiceProvider(app()))->boot();

    return app(IssueReporter::class);
}

function throwFromHere(): RuntimeException
{
    return new RuntimeException('Order 42 could not be paid', 7, new LogicException('Gateway said no'));
}

/**
 * A failed insert, as Laravel reports it: the values are in its message and in the database's.
 */
function failedInsert(string $driverMessage, string $sql = 'insert into users (email, ic) values (?, ?)'): QueryException
{
    return new QueryException('mysql', $sql, ['jane@example.com', '900101-14-5678'], new PDOException($driverMessage));
}

beforeEach(function () {
    Http::fake(['dashboard.test/*' => Http::response(['accepted' => 1], 202)]);
});

it('sends what the exception handler reports to the issues endpoint', function () {
    bootReporterInProduction();

    app(ExceptionHandler::class)->report(throwFromHere());
    app()->terminate();

    Http::assertSent(function (ClientRequest $request): bool {
        $issue = $request['issues'][0];

        return $request->url() === 'https://dashboard.test/ingest/issues'
            && $request->hasHeader('Authorization', 'Bearer bpx_test')
            && $issue['class'] === RuntimeException::class
            && $issue['message'] === 'Order 42 could not be paid'
            && $issue['code'] === '7'
            && $issue['line'] === (new ReflectionFunction('throwFromHere'))->getStartLine() + 2
            && $issue['occurrences'] === 1
            && $issue['previous'][0]['class'] === LogicException::class
            && $issue['context']['type'] === 'command'
            && $issue['environment']['app_env'] === 'production'
            && $issue['snippet']['file'] === 'tests/Feature/IssueReporterTest.php'
            && $issue['snippet']['line'] === $issue['line']
            && $issue['snippet']['lines'] !== [];
    });
});

it('still lets the handler log the exception', function () {
    Log::spy();
    bootReporterInProduction();

    app(ExceptionHandler::class)->report(throwFromHere());

    Log::shouldHaveReceived('error')->once();
});

it('marks vendor frames and keeps the stack innermost first', function () {
    $reporter = bootReporterInProduction();

    $reporter->capture(throwFromHere());

    $trace = $reporter->pending()[0]['trace'];

    expect($trace[0]['file'])->toEndWith('IssueReporterTest.php')
        ->and($trace[0]['function'])->toBe('throwFromHere')
        ->and($trace[0]['app'])->toBeTrue()
        ->and(collect($trace)->where('app', false)->isNotEmpty())->toBeTrue()
        ->and(collect($trace)->every(fn (array $frame): bool => ! array_key_exists('args', $frame)))->toBeTrue();
});

it('shows the app code that led to an exception thrown inside vendor', function () {
    $reporter = bootReporterInProduction();

    try {
        $line = __LINE__ + 1;
        collect()->firstOrFail();
    } catch (ItemNotFoundException $exception) {
        $reporter->capture($exception);
    }

    $issue = $reporter->pending()[0];

    expect($issue['file'])->toStartWith('vendor/laravel/framework/')
        ->and($issue['trace'][0]['app'])->toBeFalse()
        ->and($issue['snippet']['file'])->toBe('tests/Feature/IssueReporterTest.php')
        ->and($issue['snippet']['line'])->toBe($line)
        ->and($issue['snippet']['lines'])->toContain('        collect()->firstOrFail();');
});

it('skips exceptions the handler does not report', function () {
    bootReporterInProduction();

    app(ExceptionHandler::class)->report(new NotFoundHttpException);
    app(ExceptionHandler::class)->report(ValidationException::withMessages(['email' => 'Required']));
    app()->terminate();

    Http::assertNothingSent();
});

it('sends a repeated exception once, counted, and holds back repeats within the throttle', function () {
    $reporter = bootReporterInProduction();
    $make = fn () => new RuntimeException('Same place');

    $reporter->capture($make());
    $reporter->capture($make());
    $reporter->flush();

    // A later request inside the throttle window: counted, not sent.
    $reporter->capture($make());
    $reporter->capture($make());
    expect($reporter->flush())->toBe(0);

    $this->travel(11)->seconds();
    $reporter->capture($make());
    $reporter->flush();

    $sent = Http::recorded()->map(fn (array $pair) => $pair[0]['issues'][0]['occurrences'])->all();

    expect($sent)->toBe([2, 3]);
});

it('sends every exception when the throttle is off', function () {
    config()->set('traffic-beacon.issue_throttle', 0);
    $reporter = bootReporterInProduction();

    foreach ([1, 2] as $attempt) {
        $reporter->capture(new RuntimeException('Again'));
        $reporter->flush();
    }

    Http::assertSentCount(2);
});

it('sends from a queue worker between jobs', function () {
    $reporter = bootReporterInProduction();

    $reporter->capture(throwFromHere());
    event(new Looping('redis', 'default'));

    Http::assertSentCount(1);
});

it('derives the issues endpoint from the traffic endpoint unless one is set', function () {
    config()->set('traffic-beacon.endpoint', 'https://dashboard.test/ingest/');
    expect(bootReporterInProduction()->endpoint())->toBe('https://dashboard.test/ingest/issues');

    config()->set('traffic-beacon.issues_endpoint', 'https://errors.test/in');
    expect(bootReporterInProduction()->endpoint())->toBe('https://errors.test/in');
});

it('captures nothing when turned off', function () {
    config()->set('traffic-beacon.capture_exceptions', false);
    bootReporterInProduction();

    app(ExceptionHandler::class)->report(throwFromHere());
    app()->terminate();

    Http::assertNothingSent();
});

it('never throws when the dashboard is down', function () {
    Http::fake(fn () => throw new RuntimeException('Connection refused'));
    $reporter = bootReporterInProduction();

    $reporter->capture(throwFromHere());

    expect($reporter->flush())->toBe(0)
        ->and($reporter->pending())->toBe([]);
});

it('sends after the response, with the route and URL without the query string', function () {
    $reporter = bootReporterInProduction();

    $this->app['router']->get('orders/{order}', function () use ($reporter) {
        $reporter->capture(new RuntimeException('Boom'));

        return 'ok';
    })->name('orders.show');

    $this->get('/orders/42?secret=abc', ['User-Agent' => 'Mozilla/5.0']);

    // Sent as the request terminated.
    expect($reporter->pending())->toBe([])
        ->and(Http::recorded(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/issues'))->first()[0]['issues'][0]['context'])->toMatchArray([
            'type' => 'request',
            'method' => 'GET',
            'url' => 'http://localhost/orders/42',
            'route' => '/orders/{order}',
            'route_name' => 'orders.show',
            'user_id' => null,
            'user_agent' => 'Mozilla/5.0',
        ]);
});

it('reports a handled exception through the facade, even one the handler skips', function () {
    bootReporterInProduction();
    Log::spy();

    try {
        throw new NotFoundHttpException('Product feed is missing');
    } catch (NotFoundHttpException $exception) {
        TrafficBeacon::report($exception);
    }

    app()->terminate();

    Log::shouldNotHaveReceived('error');
    Http::assertSent(fn (ClientRequest $request): bool => $request['issues'][0]['class'] === NotFoundHttpException::class
        && $request['issues'][0]['handled'] === true);
});

it('counts a handled and an unhandled exception from the same place apart', function () {
    $reporter = bootReporterInProduction();
    $exception = throwFromHere();

    $reporter->capture($exception);
    TrafficBeacon::report($exception);

    expect(collect($reporter->pending())->pluck('handled')->all())->toBe([false, true]);
});

it('drops manual reports while the beacon is not listening, as in the site\'s own tests', function () {
    app()->forgetInstance(IssueReporter::class);

    TrafficBeacon::report(throwFromHere());

    expect(app(IssueReporter::class)->pending())->toBe([]);
});

it('never sends a secret in the address of the page that crashed', function (?string $route, string $path, string $expected) {
    $reporter = bootReporterInProduction();

    if ($route !== null) {
        $this->app['router']->get($route, function () use ($reporter) {
            $reporter->capture(new RuntimeException('Boom'));
        });
        $this->get($path.'?email=jane@example.com');
        $url = Http::recorded(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/issues'))->first()[0]['issues'][0]['context']['url'];
    } else {
        // Crashed before a route was matched.
        $this->app->instance('request', Request::create('http://localhost'.$path));
        $this->app['request']->setRouteResolver(fn () => null);
        $url = VisitedPath::url($this->app['request']);
    }

    expect($url)->toBe('http://localhost'.$expected);
})->with([
    'reset token' => ['reset-password/{token}', '/reset-password/abc123', '/reset-password/{token}'],
    'verification hash' => ['verify/{id}/{hash}', '/verify/7/f00d', '/verify/7/{hash}'],
    'ordinary ID' => ['orders/{order}', '/orders/42', '/orders/42'],
    'home page' => ['/', '/', ''],
    'no route: token' => [null, '/reset-password/9f86d081884c7d659a2feaa0c55ad015', '/reset-password/{hidden}'],
    'no route: mixed token' => [null, '/r/aB3-xY9_kLmN0pQrStUvWxYz-123456789', '/r/{hidden}'],
    'no route: email' => [null, '/u/jane@example.com', '/u/{hidden}'],
    'no route: UUID, ID and slug' => [null, '/a/6f1c1a52-8a3e-4c0b-9d3e-2b7f1f0a9c11/42/how-to-file-your-2026-tax-return', '/a/6f1c1a52-8a3e-4c0b-9d3e-2b7f1f0a9c11/42/how-to-file-your-2026-tax-return'],
]);

it('sends a failed query without its values', function (string $driver, string $expected) {
    $reporter = bootReporterInProduction();
    $query = failedInsert($driver);

    $reporter->capture(new RuntimeException('Import failed: '.$query->getMessage(), 0, $query));
    $issue = $reporter->pending()[0];

    // The snippet is this file's own code.
    expect(json_encode([...$issue, 'snippet' => null]))->not->toContain('jane@example.com')->not->toContain('900101-14-5678')
        ->and($issue['message'])->toBe("Import failed: {$expected} (Connection: mysql, SQL: insert into users (email, ic) values (?, ?))")
        ->and($issue['previous'][0]['message'])->toBe("{$expected} (Connection: mysql, SQL: insert into users (email, ic) values (?, ?))")
        ->and($issue['previous'][1]['message'])->toBe($expected);
})->with([
    'MySQL' => ["Duplicate entry 'jane@example.com-900101-14-5678' for key 'users_email_unique'", "Duplicate entry '?' for key 'users_email_unique'"],
    'PostgreSQL' => ['Key (email)=(jane@example.com) already exists.', 'Key (email)=(?) already exists.'],
    'a bound value' => ['Data too long near jane@example.com', 'Data too long near ?'],
    'no value' => ["Unknown column 'ic' in 'field list'", "Unknown column 'ic' in 'field list'"],
]);

it('hides values written into the SQL itself', function () {
    $reporter = bootReporterInProduction();

    $reporter->capture(failedInsert('Lost connection', "select * from users where email = 'o''neil@example.com' and id = 5"));

    expect($reporter->pending()[0]['message'])->toBe("Lost connection (Connection: mysql, SQL: select * from users where email = '?' and id = 5)");
});

it('sends an exception whose text or names the dashboard would not accept', function () {
    $reporter = bootReporterInProduction();
    $anonymous = new class("Bad \xB1\x31 bytes") extends RuntimeException {};

    $reporter->capture($anonymous);

    expect($reporter->flush())->toBe(1)
        ->and(Http::recorded()->first()[0]['issues'][0])->toMatchArray(['class' => 'RuntimeException@anonymous', 'message' => 'Bad ?1 bytes']);
});

it('drops only the bad report when the dashboard turns down a batch', function () {
    Http::swap(new Factory);
    Http::fake(fn (ClientRequest $request) => Http::response([], collect($request['issues'])->contains('message', 'bad') ? 422 : 202));
    $reporter = bootReporterInProduction();

    foreach (['one', 'bad', 'two'] as $message) {
        $reporter->capture(new ErrorException($message, line: strlen($message) + ord($message)));
    }
    $reporter->flush();

    $accepted = Http::recorded(fn (ClientRequest $request, $response): bool => $response->successful())->map(fn (array $pair) => $pair[0]['issues'][0]['message'])->values()->all();
    expect($accepted)->toBe(['one', 'two'])
        ->and((new DashboardClient(config('traffic-beacon')))->kept())->toBe(0);
});

it('names the queued job that crashed, until the worker moves on', function () {
    $reporter = bootReporterInProduction();
    $job = new class extends FakeJob
    {
        public function getRawBody()
        {
            return json_encode(['displayName' => 'App\\Jobs\\SendInvoice', 'job' => 'x']);
        }
    };

    event(new JobProcessing('redis', $job));
    $reporter->capture(new RuntimeException('In the job'));
    event(new Looping('redis', 'default'));

    event(new JobProcessing('redis', $job));
    event(new JobProcessed('redis', $job));
    $reporter->capture(new LogicException('Between jobs'));

    expect(Http::recorded()->first()[0]['issues'][0]['context']['job'])->toBe('App\\Jobs\\SendInvoice')
        ->and($reporter->pending()[0]['context']['job'])->toBeNull();
});
