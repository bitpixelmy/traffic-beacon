<?php

namespace Bitpixel\TrafficBeacon\Console;

use Bitpixel\TrafficBeacon\BeaconBuffer;
use Bitpixel\TrafficBeacon\SecurityReporter;
use Bitpixel\TrafficBeacon\Support\DashboardClient;
use Illuminate\Console\Command;

class FlushBeacons extends Command
{
    protected $signature = 'traffic-beacon:flush';

    protected $description = 'Send buffered traffic beacons to the dashboard';

    public function handle(BeaconBuffer $buffer, SecurityReporter $security): int
    {
        $result = $buffer->flush();
        $security->flush();

        $resent = (new DashboardClient(config('traffic-beacon')))->resend();

        if ($resent > 0) {
            $this->components->info("Sent {$resent} reports kept from earlier.");
        }

        if ($result->dropped() > 0) {
            $this->components->error("Sent {$result->sent} beacons, dropped {$result->dropped()}. Check the log for why.");

            return self::FAILURE;
        }

        $this->components->info("Sent {$result->sent} beacons.");

        return self::SUCCESS;
    }
}
