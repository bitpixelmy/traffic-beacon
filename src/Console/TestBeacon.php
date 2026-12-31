<?php

namespace Bitpixel\TrafficBeacon\Console;

use Bitpixel\TrafficBeacon\Support\DashboardClient;
use Illuminate\Console\Command;

/**
 * Checks a site's setup: that the beacon is on, and that each of the dashboard's
 * endpoints can be reached and takes the token. Nothing is reported.
 */
class TestBeacon extends Command
{
    protected $signature = 'traffic-beacon:test';

    protected $description = 'Check that this site can report to the dashboard';

    public function handle(): int
    {
        /** @var array<string, mixed> $config */
        $config = config('traffic-beacon');
        $client = new DashboardClient($config);

        if (! $config['enabled']) {
            $this->components->error('The beacon is off. Set TRAFFIC_BEACON_ENABLED=true.');

            return self::FAILURE;
        }

        if (! $client->configured()) {
            $this->components->error('Set TRAFFIC_BEACON_ENDPOINT and TRAFFIC_BEACON_TOKEN first. If they are in .env, run php artisan config:clear.');

            return self::FAILURE;
        }

        $kinds = array_keys(array_filter([
            'traffic' => true,
            'issues' => $config['capture_exceptions'] ?? true,
            'jobs' => $config['track_jobs'] ?? true,
            'schedule' => $config['track_schedule'] ?? true,
            'security' => $config['track_security'] ?? true,
            'packages' => $config['track_packages'] ?? true,
        ]));
        $passed = true;

        foreach ($kinds as $kind) {
            $result = $client->check($kind);
            $passed = $passed && $result['ok'];
            $this->components->twoColumnDetail(ucfirst($kind).' <fg=gray>'.$client->endpoint($kind).'</>', $result['ok'] ? '<fg=green>OK</>' : '<fg=red>FAILED</>');

            if (! $result['ok']) {
                $this->components->warn($result['detail']);
            }
        }

        if (($kept = $client->kept()) > 0) {
            $this->components->info("{$kept} reports are kept on this server, waiting to be sent.");
        }

        if (! $passed) {
            $this->components->error('Some checks failed.');

            return self::FAILURE;
        }

        $this->components->info('This site can report to the dashboard.');

        return self::SUCCESS;
    }
}
