<?php

namespace Bitpixel\TrafficBeacon;

use Bitpixel\TrafficBeacon\Support\DashboardClient;
use Bitpixel\TrafficBeacon\Support\Delivery;
use Bitpixel\TrafficBeacon\Support\Text;
use Composer\Autoload\ClassLoader;
use Illuminate\Support\Facades\Log;
use ReflectionClass;
use RuntimeException;
use Throwable;

/**
 * Tells the dashboard which Composer packages the site runs, once a day and after they
 * change, so it can point out versions with a known security hole.
 *
 * Only the names and versions of packages from packagist.org are sent. Private packages, and
 * those from elsewhere, are left out: their names are nobody's business.
 *
 * Nothing here ever throws: reporting must never be able to break the site.
 */
class PackageReporter
{
    private const string MARKER = 'packages';

    private const int EVERY_SECONDS = 86400;

    /** After the dashboard couldn't be reached. */
    private const int RETRY_SECONDS = 600;

    /** The most the dashboard takes. */
    private const int MAX_PACKAGES = 1000;

    private readonly DashboardClient $dashboard;

    private readonly string $installed;

    /**
     * @param  array<string, mixed>  $config
     * @param  string|null  $installed  Composer's own list of what is installed.
     */
    public function __construct(private readonly array $config, ?string $installed = null)
    {
        $this->dashboard = new DashboardClient($config);
        $this->installed = $installed ?? dirname((string) (new ReflectionClass(ClassLoader::class))->getFileName()).'/installed.json';
    }

    public function enabled(): bool
    {
        return (bool) ($this->config['enabled'] ?? false)
            && (bool) ($this->config['track_packages'] ?? true)
            && $this->dashboard->configured();
    }

    public function reportIfDue(): void
    {
        try {
            if ($this->dashboard->paused() || ! $this->isDue()) {
                return;
            }

            // Noted first, so other requests at the same moment don't send them too. A report
            // that fails isn't kept: it is made again later, from what is installed by then.
            $this->tryAgainIn(self::RETRY_SECONDS);
            $packages = $this->packages();

            if ($packages === [] || $this->dashboard->post('packages', ['packages' => $packages], DashboardClient::newId()) !== Delivery::Later) {
                $this->tryAgainIn(self::EVERY_SECONDS);
            }
        } catch (Throwable $exception) {
            Log::warning('Traffic beacon could not report the installed packages.', ['error' => $exception->getMessage()]);
        }
    }

    /**
     * Whether it's time, or the packages changed since the last try.
     */
    private function isDue(): bool
    {
        clearstatcache(true, $this->installed);
        $changedAt = @filemtime($this->installed);
        $marker = json_decode((string) @file_get_contents($this->directory().'/'.self::MARKER), true);

        return $changedAt !== false
            && (! is_array($marker) || ($marker['changed_at'] ?? null) !== $changedAt || now()->getTimestamp() >= (int) ($marker['next'] ?? 0));
    }

    /**
     * @throws RuntimeException when it can't be written, as they would be sent on every request
     */
    private function tryAgainIn(int $seconds): void
    {
        $directory = $this->directory();
        $marker = json_encode(['changed_at' => @filemtime($this->installed), 'next' => now()->getTimestamp() + $seconds]);

        if ((! is_dir($directory) && ! @mkdir($directory, 0775, true) && ! is_dir($directory)) || @file_put_contents($directory.'/'.self::MARKER, $marker, LOCK_EX) === false) {
            throw new RuntimeException("Can't write to {$directory}.");
        }
    }

    private function directory(): string
    {
        return rtrim((string) ($this->config['spool_path'] ?? storage_path('framework/cache/traffic-beacon')), '/');
    }

    /**
     * @return list<array{name: string, version: string}>
     */
    private function packages(): array
    {
        $installed = json_decode((string) file_get_contents($this->installed), true);
        $packages = [];

        foreach ((array) ($installed['packages'] ?? []) as $package) {
            $isPublic = str_starts_with((string) ($package['notification-url'] ?? ''), 'https://packagist.org/');

            if ($isPublic && isset($package['name'], $package['version'])) {
                $packages[] = ['name' => Text::clean((string) $package['name'], 150), 'version' => Text::clean((string) $package['version'], 50)];
            }
        }

        return array_slice($packages, 0, self::MAX_PACKAGES);
    }
}
