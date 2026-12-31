<?php

namespace Bitpixel\TrafficBeacon;

use Bitpixel\TrafficBeacon\Support\DashboardCheck;
use Bitpixel\TrafficBeacon\Support\DashboardClient;
use Bitpixel\TrafficBeacon\Support\Text;
use Bitpixel\TrafficBeacon\Support\ThreatDetector;
use Bitpixel\TrafficBeacon\Support\VisitedPath;
use Bitpixel\TrafficBeacon\Support\Visitor;
use Closure;
use Illuminate\Auth\Events\Attempting;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\PasswordResetLinkSent;
use Illuminate\Auth\Events\Registered;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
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
 *   exist, many failed sign-ins, a sign-in that worked after many that didn't, sign-ins to
 *   many accounts, many numbered records refused, and many sign-ups or password resets.
 *   Below the limits nothing is reported, so a mistyped password or a broken link stays
 *   private.
 * - Admins' sign-ins are sent too, once the site says who its admins are (adminsAre), so the
 *   dashboard can notice one from a country they never signed in from.
 *
 * What is sent: the kind of attack, the IP and country, the method, status, path (without
 * the query string) and time. Never a form's contents, a password, or which account was
 * tried. An admin's account is a hash that only tells it apart from the site's others.
 *
 * @phpstan-type SecurityEvent array{type: string, rule: string, ip: string, country: string|null, method: string, path: string, status: int|null, hits: int, timestamp: int, account?: string}
 */
class SecurityReporter
{
    private const string CACHE_PREFIX = 'traffic-beacon:security:';

    /** Set on the request while a sign-in form is being checked. */
    private const string ATTEMPTING = 'traffic_beacon.signing_in';

    /** Crawlers that look up a site's old addresses for years after they are gone. */
    private const string SEARCH_ENGINES = '/googlebot|bingbot|duckduckbot|applebot|yandexbot|baiduspider|slurp/i';

    /** Set on the request once its password reset was counted. */
    private const string RESET_COUNTED = 'traffic_beacon.reset_counted';

    /**
     * How many within how many minutes, where a published config doesn't say.
     *
     * @var array<string, array{limit: int, minutes: int}>
     */
    private const array DEFAULT_LIMITS = [
        'scan' => ['limit' => 20, 'minutes' => 5],
        'password_guessing' => ['limit' => 10, 'minutes' => 15],
        'many_accounts' => ['limit' => 10, 'minutes' => 60],
        'record_guessing' => ['limit' => 20, 'minutes' => 10],
        'form_flood' => ['limit' => 10, 'minutes' => 60],
    ];

    /** @var (Closure(Authenticatable): bool)|null */
    private static ?Closure $isAdmin = null;

    private readonly BeaconBuffer $buffer;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(private readonly array $config, private readonly ThreatDetector $detector = new ThreatDetector)
    {
        $this->buffer = new BeaconBuffer($config, 'security');
    }

    /**
     * Say which of the site's users are admins, in a service provider's boot():
     *
     *     SecurityReporter::adminsAre(fn (User $user): bool => $user->is_admin);
     *
     * Without it no sign-in by an admin is reported.
     *
     * @param  (callable(Authenticatable): bool)|null  $callback
     */
    public static function adminsAre(?callable $callback): void
    {
        self::$isAdmin = $callback === null ? null : $callback(...);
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
            if (DashboardCheck::isGenuine($request, $this->config)) {
                return;
            }

            $status = $response->getStatusCode();
            $threat = $this->detector->detect($request);

            if ($threat !== null) {
                $this->report($request, $threat['type'], $threat['rule'], $status);
            } elseif (in_array($status, [403, 404], true) && $this->mayBeScanning($request)) {
                $this->countRefusal($request, $status);
            }

            // Asked for an account that doesn't exist, which Laravel has no event for.
            if ($request->isMethod('POST') && $this->routeOf($request)?->getName() === 'password.email') {
                $this->countPasswordReset($request);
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
        $this->safely(function () use ($event): void {
            $request = request();
            $account = $this->accountHash($event);

            // By itself, so a mistake in the site's own rule can't stop the checks below.
            $this->safely(function () use ($request, $event, $account): void {
                if (self::$isAdmin !== null && (self::$isAdmin)($event->user)) {
                    $this->report($request, 'admin_sign_in', 'signed_in', account: $account);
                }
            });

            if ($request->attributes->get(self::ATTEMPTING) && $this->isFirst($request, 'account:'.$account, 'many_accounts')) {
                $this->countTowards($request, 'many_accounts', 'one_ip', $this->visitorKey($request, 'accounts'));
            }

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

    public function signedUp(Registered $event): void
    {
        $this->safely(function (): void {
            // Accounts made by a command or a queued job have no page they came from.
            if ($this->routeOf(request()) !== null) {
                $this->countTowards(request(), 'form_flood', 'sign_ups', $this->visitorKey(request(), 'sign-ups'));
            }
        });
    }

    public function passwordResetSent(PasswordResetLinkSent $event): void
    {
        $this->safely(function (): void {
            if ($this->routeOf(request()) !== null) {
                $this->countPasswordReset(request());
            }
        });
    }

    public function flush(): FlushResult
    {
        return $this->buffer->flush();
    }

    /**
     * Count a page that doesn't exist towards scanning, or a numbered record of a page that
     * does (/orders/42) towards guessing record numbers, each record once.
     */
    private function countRefusal(Request $request, int $status): void
    {
        $route = $this->routeOf($request);
        $numbers = array_filter($route?->hasParameters() ? $route->originalParameters() : [], fn (mixed $value): bool => is_scalar($value) && ctype_digit((string) $value));

        if ($route !== null && $numbers !== []) {
            if ($this->isFirst($request, 'record:'.$route->uri().'|'.implode('|', $numbers), 'record_guessing')) {
                $this->countTowards($request, 'record_guessing', 'refused', $this->visitorKey($request, 'records'), $status);
            }
        } elseif ($status === 404) {
            $this->countTowards($request, 'scan', 'not_found', $this->visitorKey($request, 'missing'), $status);
        }
    }

    private function countPasswordReset(Request $request): void
    {
        if (! $request->attributes->get(self::RESET_COUNTED)) {
            $request->attributes->set(self::RESET_COUNTED, true);
            $this->countTowards($request, 'form_flood', 'password_resets', $this->visitorKey($request, 'resets'));
        }
    }

    /**
     * Whether this visitor does this for the first time within the type's minutes.
     */
    private function isFirst(Request $request, string $what, string $type): bool
    {
        $visitor = $this->visitorKey($request, 'seen');

        return $visitor !== null && $this->cache()->add($visitor.':'.hash('sha256', $what), true, $this->minutes($type) * 60);
    }

    private function routeOf(Request $request): ?Route
    {
        $route = $request->route();

        return $route instanceof Route ? $route : null;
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

    private function report(Request $request, string $type, string $rule, ?int $status = null, int $hits = 1, ?string $account = null): void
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
            ...($account === null ? [] : ['account' => $account]),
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

    /**
     * An account as a hash made with the site's token, which the dashboard doesn't have, so
     * it can't be turned back into an ID.
     */
    private function accountHash(Login $event): string
    {
        return hash_hmac('sha256', $event->guard.'|'.$event->user->getAuthIdentifier(), (string) $this->config['token']);
    }

    private function limit(string $type): int
    {
        return max(2, (int) ($this->config['security'][$type]['limit'] ?? self::DEFAULT_LIMITS[$type]['limit']));
    }

    private function minutes(string $type): int
    {
        return max(1, (int) ($this->config['security'][$type]['minutes'] ?? self::DEFAULT_LIMITS[$type]['minutes']));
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
