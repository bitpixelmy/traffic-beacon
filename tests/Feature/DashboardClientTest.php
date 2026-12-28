<?php

use Bitpixel\TrafficBeacon\BeaconBuffer;
use Bitpixel\TrafficBeacon\Support\DashboardClient;
use Bitpixel\TrafficBeacon\Support\Delivery;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Fake a dashboard whose answer can be changed as the test goes on.
 */
function dashboardAnswering(int &$status): void
{
    Http::fake(function () use (&$status) {
        return $status === 0 ? Http::failedConnection()() : Http::response([], $status);
    });
}

function client(array $overrides = []): DashboardClient
{
    return new DashboardClient(array_merge(config('traffic-beacon'), $overrides));
}

it('keeps a report the dashboard could not take, and sends it once it can', function (int $failure) {
    $status = $failure;
    dashboardAnswering($status);

    expect(client()->deliver('issues', ['issues' => [['message' => 'first']]]))->toBe(Delivery::Later)
        ->and(client()->kept())->toBe(1);

    $status = 202;
    $this->travel(16)->seconds();

    expect(client()->resend())->toBe(1)->and(client()->kept())->toBe(0);

    // Sent again under the same ID (an attempt that never connected isn't recorded).
    $sent = Http::recorded()->map(fn (array $pair) => $pair[0]);
    expect($sent->last()['issues'])->toBe([['message' => 'first']])
        ->and($sent->map(fn (Request $request) => $request->header('X-Beacon-Report')[0])->unique())->toHaveCount(1)
        ->and($sent->last()->header('X-Beacon-Report')[0])->toHaveLength(32);
})->with(['unreachable' => 0, 'down' => 503, 'wrong token' => 401, 'too many' => 429]);

it('does not keep a report the dashboard will never take', function (int $answer) {
    $status = $answer;
    dashboardAnswering($status);

    client()->deliver('issues', ['issues' => [['message' => 'bad']]]);

    expect(client()->kept())->toBe(0)->and(client()->paused())->toBeFalse();
})->with(['invalid' => 422, 'no such endpoint' => 404]);

it('leaves the dashboard alone for longer after each failure, up to a minute', function () {
    Log::spy();
    $status = 503;
    dashboardAnswering($status);

    foreach ([15, 30, 60, 60] as $attempt => $pause) {
        client()->post('jobs', []);
        $this->travel($pause - 1)->seconds();
        client()->post('jobs', []);
        Http::assertSentCount($attempt + 1);
        $this->travel(1)->seconds();
    }

    Log::shouldHaveReceived('warning')->times(4);

    $status = 202;
    client()->post('jobs', []);
    $status = 503;
    client()->post('jobs', []);
    $this->travel(15)->seconds();
    expect(client()->paused())->toBeFalse();
});

it('keeps beacons in the buffer while paused', function () {
    $status = 503;
    dashboardAnswering($status);
    client()->post('jobs', []);
    $buffer = new BeaconBuffer(config('traffic-beacon'));
    $buffer->push($this->beacon('/kept'));

    $buffer->flushIfDue();
    Http::assertSentCount(1);

    $status = 202;
    $this->travel(16)->seconds();
    $buffer->flushIfDue();

    Http::assertSent(fn (Request $request): bool => ($request['beacons'][0]['path'] ?? null) === '/kept');
});

it('sends kept reports oldest first, and stops at the first failure', function () {
    $status = 202;
    dashboardAnswering($status);
    foreach (['one', 'two', 'three'] as $message) {
        client()->keep('issues', ['issues' => [['message' => $message]]]);
    }

    $status = 503;
    expect(client()->resend())->toBe(0)->and(client()->kept())->toBe(3);
    Http::assertSentCount(1);

    $status = 202;
    $this->travel(16)->seconds();
    expect(client()->resend())->toBe(3)
        ->and(Http::recorded()->skip(1)->map(fn (array $pair) => $pair[0]['issues'][0]['message'])->values()->all())->toBe(['one', 'two', 'three']);
});

it('drops kept reports too old for the dashboard, and damaged ones', function () {
    $status = 202;
    dashboardAnswering($status);
    client()->keep('issues', ['issues' => [['message' => 'old']]]);
    file_put_contents($this->spoolPath.'/unsent/0-broken.json', '{"id":');

    $this->travel(4)->days();

    expect(client()->resend())->toBe(0)->and(client()->kept())->toBe(0);
    Http::assertNothingSent();
});

it('never throws when it cannot write to disk', function () {
    $status = 503;
    dashboardAnswering($status);
    file_put_contents($this->spoolPath, 'a file where the directory should be');

    expect(client()->deliver('issues', ['issues' => [[]]]))->toBe(Delivery::Later);

    unlink($this->spoolPath);
});

it('checks each endpoint without reporting anything', function () {
    // An empty report with a valid token gets as far as validation.
    Http::fake([
        'dashboard.test/ingest' => Http::response([], 422),
        'dashboard.test/ingest/*' => Http::response([], 422),
    ]);

    $this->artisan('traffic-beacon:test')->expectsOutputToContain('This site can report to the dashboard.')->assertSuccessful();

    Http::assertSentCount(5);
    Http::assertNotSent(fn (Request $request): bool => $request->data() !== []);
});

it('says what is wrong with the setup', function (int $answer, string $message) {
    $status = $answer;
    dashboardAnswering($status);

    $this->artisan('traffic-beacon:test')->expectsOutputToContain($message)->assertFailed();
})->with([
    [401, 'TRAFFIC_BEACON_TOKEN'],
    [404, 'TRAFFIC_BEACON_ENDPOINT'],
    [0, 'reach the dashboard'],
]);

it('says when the beacon is off or not set up', function (string $key, mixed $value, string $message) {
    Http::fake();
    config()->set("traffic-beacon.{$key}", $value);

    $this->artisan('traffic-beacon:test')->expectsOutputToContain($message)->assertFailed();
    Http::assertNothingSent();
})->with([
    ['enabled', false, 'The beacon is off'],
    ['token', null, 'Set TRAFFIC_BEACON_ENDPOINT and TRAFFIC_BEACON_TOKEN'],
]);
