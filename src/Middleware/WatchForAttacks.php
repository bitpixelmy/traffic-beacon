<?php

namespace Bitpixel\TrafficBeacon\Middleware;

use Bitpixel\TrafficBeacon\SecurityReporter;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Hands every request to the SecurityReporter once its response has been sent, so checking
 * it never makes a visitor wait. Unlike RecordTrafficBeacon it skips nothing: bots, unknown
 * addresses and sampled-out requests are what attacks are made of.
 */
class WatchForAttacks
{
    public function __construct(private readonly SecurityReporter $reporter) {}

    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        $this->reporter->inspect($request, $response);
    }
}
