<?php

namespace Bitpixel\TrafficBeacon\Support;

use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Str;

/**
 * The path a request actually opened, without its query string or its secrets: route
 * parameters that look secret, such as a password-reset `{token}` or an
 * email-verification `{hash}`, stay placeholders.
 */
final class VisitedPath
{
    /** Route parameters whose values are never sent. */
    private const string SECRET_PARAMETER = '/token|password|secret|signature|hash|code|key/i';

    /** A path segment long and random enough to be a token, or an email address. UUIDs and slugs aren't. */
    private const string SECRET_SEGMENT = '/^(?!\d+$)(?![0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$)(?=.*\d)(?=.*[a-z])[\w.~=%+]{20,}$|^(?-i:(?=.*[a-z])(?=.*[A-Z])(?=.*\d))[\w.~=%+-]{32,}$|@|%40/i';

    /**
     * The route pattern with each parameter filled in, or null when no route matched.
     */
    public static function fromRoute(Request $request): ?string
    {
        $route = $request->route();

        // No route, or one never bound to the request, has no parameter values to fill in.
        if (! $route instanceof Route || (str_contains($route->uri(), '{') && ! $route->hasParameters())) {
            return null;
        }

        $path = preg_replace_callback('/\{(\w+)\??\}/', function (array $match) use ($route): string {
            $value = $route->originalParameter($match[1]);

            return match (true) {
                $value === null || $value === '' => '',
                preg_match(self::SECRET_PARAMETER, $match[1]) === 1 => '{'.$match[1].'}',
                default => (string) $value,
            };
        }, $route->uri());

        return Str::limit('/'.trim((string) preg_replace('#/{2,}#', '/', (string) $path), '/'), 500, '');
    }

    /**
     * The full address for a crash report. Without a matched route there are no parameter
     * names to go by, so segments that look like a token or an email are left out instead.
     */
    public static function url(Request $request): string
    {
        $path = self::path($request);

        return Text::clean($request->getSchemeAndHttpHost().$request->getBaseUrl().($path === '/' ? '' : $path), 500);
    }

    /**
     * The path that was opened, whether or not the site has such a page, never the query string.
     */
    public static function path(Request $request): string
    {
        return Text::clean(self::fromRoute($request) ?? '/'.implode('/', array_map(
            fn (string $segment): string => preg_match(self::SECRET_SEGMENT, $segment) === 1 ? '{hidden}' : $segment,
            explode('/', trim($request->getPathInfo(), '/')),
        )), 500);
    }
}
