<?php

namespace Bitpixel\TrafficBeacon\Support;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use JsonException;
use Throwable;

/**
 * Hands reports to the dashboard's ingest endpoints with the site's token.
 *
 * - **When the dashboard can't take them**, crash, job, schedule and security reports are kept as
 *   files on this server's disk, and sent once it can. Each carries an ID, so a report the
 *   dashboard did take, but was too slow to confirm, isn't counted twice.
 * - **An outage costs the site next to nothing**: after a failure nothing is sent for a
 *   while (15 seconds, then up to a minute), so requests don't each wait for a timeout and
 *   the log isn't filled.
 * - **One bad report can't take others down with it**: when the dashboard turns down a
 *   batch, its reports are sent one by one and only the bad ones are dropped.
 *
 * Nothing here ever throws: reporting must never be able to break the site.
 */
final class DashboardClient
{
    /** Tells the dashboard which report this is, so one sent twice counts once. */
    public const string ID_HEADER = 'X-Beacon-Report';

    private const string PAUSE_FILE = 'paused.json';

    private const string KEPT_DIRECTORY = 'unsent';

    /** Seconds to hold off after the first failure; doubled for each one after it. */
    private const int FIRST_PAUSE = 15;

    private const int LONGEST_PAUSE = 60;

    /** The dashboard turns away reports older than 7 days. */
    private const int KEEP_SECONDS = 3 * 86400;

    /** Most that is kept on disk, so a long outage can't fill it. The oldest go first. */
    private const int KEEP_BYTES = 20 * 1024 * 1024;

    private const int KEEP_FILES = 1000;

    /** Seconds one process may spend sending kept reports before leaving the rest for later. */
    private const float RESEND_SECONDS = 2.0;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(private readonly array $config) {}

    public function configured(): bool
    {
        return filled($this->config['endpoint'] ?? null) && filled($this->config['token'] ?? null);
    }

    /**
     * Where a kind of report goes: "traffic" to the configured endpoint, the others to an
     * endpoint of their own or, by default, a path below it (https://dashboard/ingest/jobs).
     */
    public function endpoint(string $kind): string
    {
        $endpoint = (string) ($this->config['endpoint'] ?? '');

        if ($kind === 'traffic') {
            return $endpoint;
        }

        $own = $this->config["{$kind}_endpoint"] ?? null;

        return filled($own) ? (string) $own : rtrim($endpoint, '/').'/'.$kind;
    }

    /**
     * Send a report, and keep it for later when the dashboard can't take it now.
     *
     * @param  'issues'|'jobs'|'schedule'|'security'|'packages'  $kind
     * @param  array<string, mixed>  $payload
     */
    public function deliver(string $kind, array $payload): Delivery
    {
        $id = self::newId();
        $delivery = $this->attempt($kind, $payload, $id);

        if ($delivery === Delivery::Later) {
            $this->keep($kind, $payload, $id);
        }

        return $delivery;
    }

    /**
     * Send a report once. While sending is paused this returns straight away, unless forced.
     *
     * @param  array<string, mixed>  $payload
     */
    public function post(string $kind, array $payload, ?string $id = null, ?int $timeout = null, bool $force = false): Delivery
    {
        if (! $force && $this->paused()) {
            return Delivery::Later;
        }

        $what = $kind === 'traffic' ? 'batch' : $kind;
        $count = ['traffic' => 'beacons', 'issues' => 'issues', 'jobs' => 'jobs', 'security' => 'security', 'packages' => 'packages'][$kind] ?? null;
        $context = $count === null ? [] : [$count => count((array) ($payload[$count] ?? []))];

        try {
            $response = $this->request($kind, Text::cleanAll($payload), $id, $timeout);
        } catch (InvalidArgumentException|JsonException $exception) {
            Log::warning("Traffic beacon {$what} could not be sent.", [...$context, 'error' => $exception->getMessage()]);

            return Delivery::Rejected;
        } catch (Throwable $exception) {
            $this->pause();
            Log::warning("Traffic beacon {$what} could not be sent.", [...$context, 'error' => $exception->getMessage()]);

            return Delivery::Later;
        }

        $status = $response->status();

        if (! $response->failed()) {
            $this->resume();

            return Delivery::Sent;
        }

        Log::warning("Traffic beacon {$what} rejected by the dashboard.", [
            ...$context,
            'status' => $status,
            'hint' => $status === 401 ? 'Check TRAFFIC_BEACON_TOKEN.' : null,
        ]);

        // Too many reports of one kind (429) needn't hold up the other kinds.
        if ($status === 401 || $status === 408 || $status >= 500) {
            $this->pause();
        }

        return match (true) {
            $status === 422 => Delivery::Invalid,
            in_array($status, [401, 408, 429], true), $status >= 500 => Delivery::Later,
            default => Delivery::Rejected,
        };
    }

    /**
     * Ask an endpoint whether it is there and takes the token, without reporting anything:
     * the empty report fails validation (422), which the dashboard only gets to with a valid
     * token.
     *
     * @return array{ok: bool, detail: string}
     */
    public function check(string $kind): array
    {
        try {
            $status = $this->request($kind, [], null, 10)->status();
        } catch (Throwable $exception) {
            return ['ok' => false, 'detail' => 'Can\'t reach the dashboard: '.$exception->getMessage()];
        }

        return match (true) {
            $status === 422, $status >= 200 && $status < 300 => ['ok' => true, 'detail' => 'OK'],
            $status === 401 => ['ok' => false, 'detail' => 'The token was refused. Check TRAFFIC_BEACON_TOKEN.'],
            $status === 404, $status === 405 => ['ok' => false, 'detail' => "Not found ({$status}). Check TRAFFIC_BEACON_ENDPOINT, or update the dashboard."],
            $status === 429 => ['ok' => false, 'detail' => 'Too many reports from this site right now (429).'],
            default => ['ok' => false, 'detail' => "The dashboard answered {$status}."],
        };
    }

    /**
     * Send what was kept while the dashboard couldn't be reached, oldest first, until one
     * fails or two seconds have gone by.
     *
     * @return int How many were sent.
     */
    public function resend(): int
    {
        try {
            return $this->resendKept();
        } catch (Throwable $exception) {
            Log::warning('Traffic beacon could not resend its kept reports.', ['error' => $exception->getMessage()]);

            return 0;
        }
    }

    /**
     * Keep a report on disk until the dashboard can take it.
     *
     * @param  array<string, mixed>  $payload
     */
    public function keep(string $kind, array $payload, ?string $id = null): void
    {
        try {
            $id ??= self::newId();
            $directory = $this->keptDirectory();
            $json = json_encode(['id' => $id, 'kind' => $kind, 'kept_at' => now()->getTimestamp(), 'payload' => Text::cleanAll($payload)], JSON_THROW_ON_ERROR);

            if (! is_dir($directory) && ! @mkdir($directory, 0775, true) && ! is_dir($directory)) {
                return;
            }

            // Written aside first, so a report is never read half-written.
            $file = sprintf('%s/%016d-%s', $directory, (int) (microtime(true) * 1_000_000), $id);

            if (@file_put_contents($file.'.tmp', $json) !== strlen($json)) {
                @unlink($file.'.tmp');
                Log::warning('Traffic beacon could not keep a report for later.', ['kind' => $kind]);

                return;
            }

            rename($file.'.tmp', $file.'.json');
            $this->trimKept();
        } catch (Throwable $exception) {
            Log::warning('Traffic beacon could not keep a report for later.', ['kind' => $kind, 'error' => $exception->getMessage()]);
        }
    }

    /**
     * How many reports are waiting on this server.
     */
    public function kept(): int
    {
        return count(glob($this->keptDirectory().'/*.json') ?: []) + count(glob($this->keptDirectory().'/*.sending') ?: []);
    }

    /**
     * Whether to leave the dashboard alone for now, after a failure.
     */
    public function paused(): bool
    {
        return $this->pauseState()['until'] > now()->getTimestamp();
    }

    public static function newId(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * Send a report, or when something in a batch is invalid, each of its reports alone.
     *
     * @param  array<string, mixed>  $payload
     */
    private function attempt(string $kind, array $payload, string $id): Delivery
    {
        $delivery = $this->post($kind, $payload, $id);
        $items = in_array($kind, ['issues', 'jobs', 'security'], true) ? array_values((array) ($payload[$kind] ?? [])) : [];

        if ($delivery !== Delivery::Invalid || count($items) < 2) {
            return $delivery;
        }

        foreach ($items as $index => $item) {
            // The IDs stay the same if the whole batch is sent again, so none counts twice.
            if ($this->post($kind, [$kind => [$item]], "{$id}-{$index}") === Delivery::Later) {
                return Delivery::Later;
            }
        }

        return Delivery::Sent;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function request(string $kind, array $payload, ?string $id, ?int $timeout): Response
    {
        return Http::withToken((string) $this->config['token'])
            ->acceptJson()
            ->withHeaders($id === null ? [] : [self::ID_HEADER => $id])
            ->connectTimeout(1)
            ->timeout(max(1, $timeout ?? (int) ($this->config['timeout'] ?? 2)))
            ->post($this->endpoint($kind), $payload);
    }

    private function resendKept(): int
    {
        $directory = $this->keptDirectory();

        if (! is_dir($directory) || $this->paused()) {
            return 0;
        }

        $this->reclaimAbandoned();

        $deadline = microtime(true) + self::RESEND_SECONDS;
        $sent = 0;

        foreach (glob($directory.'/*.json') ?: [] as $file) {
            if (microtime(true) >= $deadline) {
                break;
            }

            // Renaming is atomic, so two processes never send the same report at once.
            $claimed = substr($file, 0, -5).'.sending';

            if (! @rename($file, $claimed)) {
                continue;
            }

            @touch($claimed);
            $report = json_decode((string) @file_get_contents($claimed), true);

            if (! is_array($report) || ! isset($report['id'], $report['kind'], $report['payload'], $report['kept_at'])
                || $report['kept_at'] < now()->getTimestamp() - self::KEEP_SECONDS) {
                @unlink($claimed);

                continue;
            }

            if ($this->attempt((string) $report['kind'], (array) $report['payload'], (string) $report['id']) === Delivery::Later) {
                @rename($claimed, $file);

                break;
            }

            @unlink($claimed);
            $sent++;
        }

        return $sent;
    }

    /**
     * Put back reports whose process died while sending them.
     */
    private function reclaimAbandoned(): void
    {
        foreach (glob($this->keptDirectory().'/*.sending') ?: [] as $file) {
            if ((int) @filemtime($file) < time() - 300) {
                @rename($file, substr($file, 0, -8).'.json');
            }
        }
    }

    private function trimKept(): void
    {
        $files = glob($this->keptDirectory().'/*.json') ?: [];
        $bytes = array_sum(array_map(fn (string $file): int => (int) @filesize($file), $files));

        while ($files !== [] && (count($files) > self::KEEP_FILES || $bytes > self::KEEP_BYTES)) {
            $oldest = array_shift($files);
            $bytes -= (int) @filesize($oldest);
            @unlink($oldest);
        }
    }

    private function pause(): void
    {
        $failures = $this->pauseState()['failures'] + 1;
        $seconds = min(self::LONGEST_PAUSE, self::FIRST_PAUSE * 2 ** min($failures - 1, 5));

        if (is_dir($this->directory()) || @mkdir($this->directory(), 0775, true)) {
            @file_put_contents($this->pauseFile(), json_encode(['until' => now()->getTimestamp() + $seconds, 'failures' => $failures]), LOCK_EX);
        }
    }

    private function resume(): void
    {
        if (is_file($this->pauseFile())) {
            @unlink($this->pauseFile());
        }
    }

    /**
     * @return array{until: int, failures: int}
     */
    private function pauseState(): array
    {
        $file = $this->pauseFile();
        $state = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;

        return ['until' => (int) ($state['until'] ?? 0), 'failures' => (int) ($state['failures'] ?? 0)];
    }

    private function pauseFile(): string
    {
        return $this->directory().'/'.self::PAUSE_FILE;
    }

    private function keptDirectory(): string
    {
        return $this->directory().'/'.self::KEPT_DIRECTORY;
    }

    private function directory(): string
    {
        return rtrim((string) ($this->config['spool_path'] ?? storage_path('framework/cache/traffic-beacon')), '/');
    }
}
