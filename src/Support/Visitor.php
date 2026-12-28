<?php

namespace Bitpixel\TrafficBeacon\Support;

use Illuminate\Http\Request;

/**
 * Who a request came from, as far as the site can tell.
 */
final class Visitor
{
    /**
     * The visitor's IP. By default this is Laravel's `$request->ip()`, which is only
     * the real visitor when the site trusts its proxies (TrustProxies). Sites behind
     * Cloudflare or a load balancer can instead name the header the proxy sets,
     * e.g. TRAFFIC_BEACON_IP_HEADER=CF-Connecting-IP. Only set it when every request
     * really comes through that proxy, because clients can forge headers.
     *
     * @param  array<string, mixed>  $config
     */
    public static function ip(Request $request, array $config): ?string
    {
        $header = $config['ip_header'] ?? null;

        if (is_string($header) && $header !== '') {
            $value = trim(explode(',', (string) $request->header($header))[0]);

            if (filter_var($value, FILTER_VALIDATE_IP) !== false) {
                return $value;
            }
        }

        return $request->ip();
    }

    /**
     * Whether Cloudflare's own headers can be believed: the request came from a proxy
     * Laravel trusts, or the site declares that every request comes via Cloudflare
     * (ip_header CF-Connecting-IP). Otherwise visitors could send them themselves.
     *
     * @param  array<string, mixed>  $config
     */
    public static function cameThroughCloudflare(Request $request, array $config): bool
    {
        return $request->isFromTrustedProxy()
            || strcasecmp((string) ($config['ip_header'] ?? ''), 'CF-Connecting-IP') === 0;
    }

    /**
     * The visitor's country by Cloudflare's reckoning, e.g. "MY".
     *
     * @param  array<string, mixed>  $config
     */
    public static function country(Request $request, array $config): ?string
    {
        $country = strtoupper((string) $request->header('CF-IPCountry'));

        // XX is Cloudflare's "unknown", and T1 its code for Tor.
        return self::cameThroughCloudflare($request, $config) && preg_match('/^(?!XX)[A-Z]{2}$/', $country) === 1 ? $country : null;
    }
}
