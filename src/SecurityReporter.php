<?php

namespace Bitpixel\TrafficBeacon;

use Bitpixel\TrafficBeacon\Support\DashboardClient;
use Bitpixel\TrafficBeacon\Support\Text;
use Bitpixel\TrafficBeacon\Support\ThreatDetector;
use Bitpixel\TrafficBeacon\Support\VisitedPath;
use Bitpixel\TrafficBeacon\Support\Visitor;
use Illuminate\Auth\Events\Attempting;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Reports signs of an attack to the dashboard's Security page. It only watches: no request
 * is ever blocked or changed.
 *
 * - One request can be enough: an attack in its address, a file only attackers look for, or
 *   a tool that names itself (ThreatDetector).
 * - Others only show as a pattern, counted per visitor in the cache: many pages that don't
 *   exist, many failed sign-ins, and a sign-in that worked after many that didn't. Below
 *   the limits nothing is reported, so a mistyped password or a broken link stays private.
 *
 * What is sent: the kind of attack, the IP and country, the method, status, path (without
 * the query string) and time. Never a form's contents, a password, or which account was tried.
 *
 * @phpstan-type SecurityEvent array{type: string, rule: string, ip: string, country: string|null, method: string, path: string, status: int|null, hits: int, timestamp: int}
 */
class SecurityReporter
{
    private const string CACHE_PREFIX = 'traffic-beacon:security:';

    /** Set on the request while a sign-in form is being checked. */
    private const string ATTEMPTING = 'traffic_beacon.signing_in';

    /** Crawlers that look up a site's old addresses for years after they are gone. */
    private const string SEARCH_ENGINES = '/googlebot|bingbot|duckduckbot|applebot|yandexbot|baiduspider|slurp/i';

    private readonly BeaconBuffer $buffer;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(private readonly array $config, private readonly ThreatDetector $detector = new ThreatDetector)
    {
        $this->buffer = new BeaconBuffer($config, 'security');
    }

    public function enabled(): bool
    {
        return (bool) ($this->config['enabled'] ?? false)
            && (bool) ($this->config['track_security'] ?? true)
            && (new DashboardClient($this->config))->configured();
    }

    /**
     * Look at a request once it has been answered, and send what has been found when it's time.
     */
    public function inspect(Request $request, Response $response): void
    {
        $this->safely(function () use ($request, $response): void {
            $status = $response->getStatusCode();
            $threat = $this->detector->detect($request);

            if ($threat !== null) {
                $this->report($request, $threat['type'], $threat['rule'], $status);
            } elseif ($status === 404 && $this->mayBeScanning($request)) {
                $this->countTowards($request, 'scan', 'not_found', $this->visitorKey($request, 'missing'), $status);
            }

            $this->buffer->flushIfDue();
        });
    }

    /**
     * A sign-in form is being checked, so a sign-in that follows used a password rather than
     * a "remember me" cookie or a link.
     */
    public function attempting(Attempting $event): void
    {
        request()->attributes->set(self::ATTEMPTING, true);
    }

    public function signInFailed(Failed $event): void
    {
        $this->safely(function () use ($event): void {
            $request = request();
            $visitor = $this->visitorKey($request, 'failed');
            $this->countTowards($request, 'password_guessing', 'one_ip', $visitor);

            // Guessing at one account from many addresses. An address with many failures of its
            // own is reported by itself, so the same ones aren't counted twice.
            $isSpreadOut = $visitor !== null && (int) $this->cache()->get($visitor) * 2 < $this->limit('password_guessing');
            $this->countTowards($request, 'password_guessing', 'one_account', $this->accountKey($event), report: $isSpreadOut);
        });
    }

    public function signedIn(Login $event): void
    {
        $this->safely(function (): void {
            $request = request();
            $key = $this->visitorKey($request, 'failed');

            if ($key === null || ! $request->attributes->get(self::ATTEMPTING)) {
                return;
            }

            if ((int) $this->cache()->get($key) >= $this->limit('password_guessing')) {
                $this->report($request, 'break_in', 'signed_in_after_guessing');
                $this->cache()->forget($key);
            }
        });
    }

    public function flush(): FlushResult
    {
        return $this->buffer->flush();
    }

    /**
     * Count one more of something, and report it each time another full limit is reached: at
     * 10 failed sign-ins, again at 20, and so on.
     */
    private function countTowards(Request $request, string $type, string $rule, ?string $key, ?int $status = null, bool $report = true): void
    {
        if ($key === null) {
            return;
        }

        $limit = $this->limit($type);
        $this->cache()->add($key, 0, $this->minutes($type) * 60);

        if ((int) $this->cache()->increment($key) % $limit === 0 && $report) {
            $this->report($request, $type, $rule, $status, $limit);
        }
    }

    private function report(Request $request, string $type, string $rule, ?int $status = null, int $hits = 1): void
    {
        $ip = Visitor::ip($request, $this->config);

        if ($ip === null) {
            return;
        }

        $this->buffer->push([
            'type' => $type,
            'rule' => $rule,
            'ip' => $ip,
            'country' => Visitor::country($request, $this->config),
            'method' => Text::clean($request->getRealMethod(), 10),
            'path' => VisitedPath::path($request),
            'status' => $status,
            'hits' => $hits,
            'timestamp' => now()->getTimestamp(),
        ]);
    }

    /**
     * Whether a missing page counts towards scanning. A page's own missing images and
     * scripts don't, nor does following a broken link on the site, nor a search engine.
     */
    private function mayBeScanning(Request $request): bool
    {
        $destination = $request->headers->get('Sec-Fetch-Dest');
        $referrer = parse_url((string) $request->headers->get('referer'), PHP_URL_HOST);

        return ($destination === null || $destination === 'document')
            && $referrer !== $request->getHost()
            && preg_match(self::SEARCH_ENGINES, (string) $request->userAgent()) !== 1;
    }

    private function visitorKey(Request $request, string $what): ?string
    {
        $ip = Visitor::ip($request, $this->config);

        return $ip === null ? null : self::CACHE_PREFIX.$what.':'.hash('sha256', $ip);
    }

    /**
     * Which account was tried, as a hash that only tells it apart from others in this site's cache.
     */
    private function accountKey(Failed $event): ?string
    {
        $names = array_filter(
            $event->credentials,
            fn (mixed $value, int|string $name): bool => is_scalar($value) && preg_match('/pass|secret|token|code/i', (string) $name) !== 1,
            ARRAY_FILTER_USE_BOTH,
        );

        return $names === [] ? null : self::CACHE_PREFIX.'account:'.hash('sha256', $event->guard.'|'.mb_strtolower(implode('|', $names)));
    }

    private function limit(string $type): int
    {
        return max(2, (int) ($this->config['security'][$type]['limit'] ?? 10));
    }

    private function minutes(string $type): int
    {
        return max(1, (int) ($this->config['security'][$type]['minutes'] ?? 10));
    }

    private function cache(): Repository
    {
        return Cache::store($this->config['cache_store'] ?? null);
    }

    /**
     * Watching for attacks must never be able to break the site.
     */
    private function safely(callable $callback): void
    {
        try {
            $callback();
        } catch (Throwable $exception) {
            Log::warning('Traffic beacon could not check a request for attacks.', ['error' => $exception->getMessage()]);
        }
    }
}
