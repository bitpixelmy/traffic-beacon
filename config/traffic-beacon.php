<?php

return [

    /*
    | Turn the beacon on or off for this site without uninstalling it:
    | TRAFFIC_BEACON_ENABLED=true|false (also accepts on/off, yes/no, 1/0).
    | Beacons are only recorded when an endpoint and token are configured too.
    | Issue a token on the dashboard under Manage → Sites.
    */

    'enabled' => filter_var(env('TRAFFIC_BEACON_ENABLED', true), FILTER_VALIDATE_BOOLEAN),

    'endpoint' => env('TRAFFIC_BEACON_ENDPOINT'),

    'token' => env('TRAFFIC_BEACON_TOKEN'),

    /*
    | Buffered beacons are sent at most once per interval, in batches of up to
    | `batch_size`. The buffer is capped so a dashboard outage can't grow it
    | without bound; the oldest beacons are dropped first.
    */

    'flush_interval' => (int) env('TRAFFIC_BEACON_FLUSH_INTERVAL', 5),

    'batch_size' => 500,

    /*
    | Also flush every few seconds from the site's scheduler, so the last
    | beacons before traffic goes quiet aren't left waiting for the next
    | request: TRAFFIC_BEACON_SCHEDULE_FLUSH=true|false. Off by default,
    | because a task that repeats more often than once a minute keeps
    | `schedule:run` running for the whole minute. Needs the scheduler.
    */

    'schedule_flush' => filter_var(env('TRAFFIC_BEACON_SCHEDULE_FLUSH', false), FILTER_VALIDATE_BOOLEAN),

    'max_buffer' => 5000,

    'timeout' => 2,

    /*
    | Fraction of requests to record (1.0 = all).
    */

    'sample_rate' => (float) env('TRAFFIC_BEACON_SAMPLE_RATE', 1.0),

    /*
    | Request paths that are never reported: health checks, dev tools and
    | background requests that aren't page views (Livewire updates, Flux and
    | Livewire assets, broadcasting auth, Sanctum's CSRF cookie).
    */

    'except' => [
        'up',
        '_debugbar/*',
        'horizon/*',
        'pulse*',
        'telescope/*',
        'livewire/*',
        'livewire-*',
        'flux/*',
        'broadcasting/*',
        'sanctum/csrf-cookie',
    ],

    /*
    | Skip crawlers, link previewers, uptime monitors and HTTP libraries
    | (matched by user agent), and requests with no user agent at all.
    */

    'ignore_bots' => (bool) env('TRAFFIC_BEACON_IGNORE_BOTS', true),

    /*
    | Real URLs. Paths are reported as route patterns (`/posts/{post}`) so no
    | IDs leave the site. With TRAFFIC_BEACON_REAL_URLS=true every request also
    | reports the path actually opened (`/posts/42`), never the query string.
    | Requests by a signed-in user always do when user tracking is on.
    */

    'real_urls' => filter_var(env('TRAFFIC_BEACON_REAL_URLS', false), FILTER_VALIDATE_BOOLEAN),

    /*
    | Header holding the real visitor IP when the site sits behind a proxy
    | that Laravel doesn't trust, e.g. "CF-Connecting-IP" behind Cloudflare.
    | Leave empty to use $request->ip(). Only set it when every request comes
    | through that proxy: otherwise visitors can forge the header.
    */

    'ip_header' => env('TRAFFIC_BEACON_IP_HEADER'),

    /*
    | Signed-in users. Off unless the site turns it on with
    | TRAFFIC_BEACON_TRACK_USERS=true: then each request made by a signed-in user
    | also names them (the guard, their ID, and their name, email and username
    | where the user model has them), so the dashboard can show which pages
    | each user visited. Every guard in config/auth.php is checked, in order;
    | list only some of them with TRAFFIC_BEACON_USER_GUARDS=web,admin. This is
    | personal data, so mention it in the site's privacy policy.
    */

    'users' => [
        'enabled' => filter_var(env('TRAFFIC_BEACON_TRACK_USERS', false), FILTER_VALIDATE_BOOLEAN),
        'guards' => array_values(array_filter(array_map('trim', explode(',', (string) env('TRAFFIC_BEACON_USER_GUARDS', ''))))),
    ],

    /*
    | Where beacons wait between flushes. When this cache store is Redis
    | (6.2+), the buffer is a Redis list. Otherwise beacons are appended to a
    | spool file in `spool_path` on the local disk. Both cost O(1) per request,
    | so Redis is optional. Crash, job and schedule reports the dashboard
    | couldn't take are always kept in `spool_path`, and sent once it can.
    */

    'cache_store' => env('TRAFFIC_BEACON_CACHE_STORE'),

    'spool_path' => env('TRAFFIC_BEACON_SPOOL_PATH', storage_path('framework/cache/traffic-beacon')),

    /*
    | Send the exceptions the site reports (its stack trace, the request's
    | route and URL without the query string, the user ID) to the dashboard's
    | Issues tab: TRAFFIC_BEACON_CAPTURE_EXCEPTIONS=true|false. Exceptions in
    | the exception handler's `dontReport` list, like 404s and validation
    | errors, are never sent. Uses the same token as the traffic beacon.
    */

    'capture_exceptions' => filter_var(env('TRAFFIC_BEACON_CAPTURE_EXCEPTIONS', true), FILTER_VALIDATE_BOOLEAN),

    /*
    | Where exceptions are sent. Leave empty to use the traffic endpoint with
    | "/issues" added, e.g. https://your-dashboard-domain.com/ingest/issues.
    */

    'issues_endpoint' => env('TRAFFIC_BEACON_ISSUES_ENDPOINT'),

    /*
    | Each kind of exception (its class and where it was thrown) is sent at
    | most once per this many seconds. The ones held back are counted and sent
    | with the next report, so a crash on every request doesn't call the
    | dashboard on every request. 0 sends every one.
    */

    'issue_throttle' => (int) env('TRAFFIC_BEACON_ISSUE_THROTTLE', 10),

    /*
    | Queued jobs. Each queue worker counts the jobs it runs, per job class, queue
    | and minute (how many finished, failed or were retried, how long they took
    | and waited), and sends the counts every `jobs_flush_interval` seconds for
    | the dashboard's Jobs tab: TRAFFIC_BEACON_TRACK_JOBS=true|false. Only the job's
    | class and timings are sent, never its payload. Jobs on the sync connection
    | aren't counted.
    */

    'track_jobs' => filter_var(env('TRAFFIC_BEACON_TRACK_JOBS', true), FILTER_VALIDATE_BOOLEAN),

    'jobs_flush_interval' => (int) env('TRAFFIC_BEACON_JOBS_FLUSH_INTERVAL', 60),

    /*
    | Scheduled tasks. The scheduler reports the tasks in its schedule (name, cron
    | expression, timezone) and how each run went (when, how long, exit code, and
    | the failing exception's class and message), so the dashboard can alert on a
    | failed or missed task, or a scheduler that stopped:
    | TRAFFIC_BEACON_TRACK_SCHEDULE=true|false. Never the task's output.
    */

    'track_schedule' => filter_var(env('TRAFFIC_BEACON_TRACK_SCHEDULE', true), FILTER_VALIDATE_BOOLEAN),

    /*
    | Where job counts and the scheduler's reports are sent. Leave empty to use
    | the traffic endpoint with "/jobs" or "/schedule" added.
    */

    'jobs_endpoint' => env('TRAFFIC_BEACON_JOBS_ENDPOINT'),

    'schedule_endpoint' => env('TRAFFIC_BEACON_SCHEDULE_ENDPOINT'),

    /*
    | Signs of an attack, for the dashboard's Security page: requests for files
    | only attackers look for, SQL or script injection in the address, known
    | attack tools, scanning and password guessing:
    | TRAFFIC_BEACON_TRACK_SECURITY=true|false. It only watches and never blocks
    | anyone. The visitor's IP is sent, so mention it in the site's privacy
    | policy; form contents, passwords and the account tried never are.
    */

    'track_security' => filter_var(env('TRAFFIC_BEACON_TRACK_SECURITY', true), FILTER_VALIDATE_BOOLEAN),

    /*
    | These are only reported once one visitor (or, for passwords, one account)
    | reaches this many within this many minutes: pages that don't exist, failed
    | sign-ins, different accounts signed in to, different numbered records
    | (/orders/42) refused, and sign-ups or password resets. They are counted
    | in `cache_store`.
    */

    'security' => [
        'scan' => ['limit' => 20, 'minutes' => 5],
        'password_guessing' => ['limit' => 10, 'minutes' => 15],
        'many_accounts' => ['limit' => 10, 'minutes' => 60],
        'record_guessing' => ['limit' => 20, 'minutes' => 10],
        'form_flood' => ['limit' => 10, 'minutes' => 60],
    ],

    /*
    | Where they are sent. Leave empty to use the traffic endpoint with
    | "/security" added.
    */

    'security_endpoint' => env('TRAFFIC_BEACON_SECURITY_ENDPOINT'),

    /*
    | Send the names and versions of the site's public Composer packages once a
    | day, so the dashboard can point out those with a known security hole.
    | Private packages are never sent: TRAFFIC_BEACON_TRACK_PACKAGES=true|false.
    */

    'track_packages' => filter_var(env('TRAFFIC_BEACON_TRACK_PACKAGES', true), FILTER_VALIDATE_BOOLEAN),

    /*
    | Where they are sent. Leave empty to use the traffic endpoint with
    | "/packages" added.
    */

    'packages_endpoint' => env('TRAFFIC_BEACON_PACKAGES_ENDPOINT'),

];
