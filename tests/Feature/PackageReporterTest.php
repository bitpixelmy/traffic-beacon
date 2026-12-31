<?php

use Bitpixel\TrafficBeacon\PackageReporter;
use Bitpixel\TrafficBeacon\Support\DashboardClient;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Http::fake(['dashboard.test/*' => Http::response(['accepted' => 1], 202)]);
    mkdir($this->spoolPath, 0775, true);
    $this->installed = $this->spoolPath.'/installed.json';
    file_put_contents($this->installed, json_encode(['packages' => [
        ['name' => 'laravel/framework', 'version' => 'v13.40.0', 'notification-url' => 'https://packagist.org/downloads/'],
        ['name' => 'acme/secret-client', 'version' => '1.0.0'],
        ['name' => 'acme/private-registry', 'version' => '1.0.0', 'notification-url' => 'https://repo.acme.test/downloads/'],
    ]]));
});

function reportPackages(): void
{
    (new PackageReporter(config('traffic-beacon'), test()->installed))->reportIfDue();
}

it('sends public packages once a day, and never private ones', function () {
    reportPackages();
    reportPackages();

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://dashboard.test/ingest/packages'
        && $request->hasHeader('Authorization', 'Bearer bpx_test')
        && $request['packages'] === [['name' => 'laravel/framework', 'version' => 'v13.40.0']]);

    $this->travel(25)->hours();
    reportPackages();
    Http::assertSentCount(2);
});

it('sends them again after an update', function () {
    reportPackages();
    touch($this->installed, time() + 10);
    reportPackages();

    Http::assertSentCount(2);
});

it('sends what is installed by then once the dashboard is back, never an old list', function () {
    Http::swap(new Factory);
    Http::fake(['dashboard.test/*' => Http::sequence()->push(status: 503)->whenEmpty(Http::response(['accepted' => 1], 202))]);

    reportPackages();
    reportPackages();
    Http::assertSentCount(1);
    expect((new DashboardClient(config('traffic-beacon')))->kept())->toBe(0);

    file_put_contents($this->installed, str_replace('v13.40.0', 'v13.46.0', file_get_contents($this->installed)));
    $this->travel(11)->minutes();
    reportPackages();
    reportPackages();

    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request): bool => $request['packages'][0]['version'] === 'v13.46.0');
});

it('does not send them on every request when it cannot write down that it did', function () {
    $file = $this->spoolPath.'/not-a-directory';
    touch($file);

    (new PackageReporter([...config('traffic-beacon'), 'spool_path' => $file], $this->installed))->reportIfDue();

    Http::assertNothingSent();
});

it('never breaks the site over a list it cannot read', function () {
    file_put_contents($this->installed, 'not json');
    reportPackages();
    unlink($this->installed);
    reportPackages();

    Http::assertNothingSent();
});

it('finds the site\'s own list, and can be turned off', function () {
    (new PackageReporter(config('traffic-beacon')))->reportIfDue();
    Http::assertSent(fn (Request $request): bool => in_array('laravel/framework', array_column($request['packages'], 'name'), true));

    expect((new PackageReporter(config('traffic-beacon')))->enabled())->toBeTrue()
        ->and((new PackageReporter([...config('traffic-beacon'), 'track_packages' => false]))->enabled())->toBeFalse();
});
