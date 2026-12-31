<?php

namespace Bitpixel\TrafficBeacon\Support;

use Illuminate\Http\Request;

/**
 * Recognises the dashboard's own daily check for exposed files, so it isn't reported as an
 * attack. The dashboard signs each address it opens with the hash of the site's token, which
 * only the two of them have: anyone can send the header, but not a signature that fits.
 */
final class DashboardCheck
{
    public const string HEADER = 'X-Dashboard-Check';

    /** How far apart the two clocks may be, and how long a signature lasts. */
    private const int VALID_SECONDS = 300;

    /**
     * @param  array<string, mixed>  $config
     */
    public static function isGenuine(Request $request, array $config): bool
    {
        $token = (string) ($config['token'] ?? '');

        if ($token === '' || preg_match('/^(\d{1,12})\.([0-9a-f]{64})$/', (string) $request->headers->get(self::HEADER), $match) !== 1) {
            return false;
        }

        return abs(now()->getTimestamp() - (int) $match[1]) <= self::VALID_SECONDS
            && hash_equals(self::signature((int) $match[1], $request->getPathInfo(), $token), $match[2]);
    }

    public static function signature(int $timestamp, string $path, string $token): string
    {
        return hash_hmac('sha256', $timestamp.'|'.$path, hash('sha256', $token));
    }
}
