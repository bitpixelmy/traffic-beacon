# BitPixel Traffic Beacon

Reports anonymised request beacons from a Laravel site to the BitPixel Deployment Monitor, so its visitors show up live on the dashboard's globe. It also reports the site's crashes, background jobs and scheduled tasks, signs of an attack, and which packages it runs.

- **Global middleware**: it registers itself, so no code changes are needed.
- **Reports the matched route pattern** (e.g. `/posts/{post}`), the status, the duration and the visitor IP. It never sends query strings, and only sends the concrete URL (with its IDs) when the site turns on real URLs, or for a signed-in user's request when user tracking is on. The dashboard uses the IP to look up a city and shows it in its incoming feed; it keeps each request for 2 days, then deletes it.
- **Runs after the response is sent** and never throws, so it can't slow down or break the site.
- **Batches beacons** and sends them at most every 5 seconds.
- **Reports exceptions** the site's exception handler reports, with their stack trace, to the Issues tab. See [Crash reporting](#crash-reporting).
- **Reports queued jobs and scheduled tasks** to the Jobs tab. See [Jobs and scheduled tasks](#jobs-and-scheduled-tasks).
- **Reports signs of an attack**, and once a day the site's public Composer packages, to the Security tab. It only watches, and never blocks. See [Attack detection](#attack-detection).

## Requirements

- PHP 8.3 or higher
- Laravel 12 or 13
- An ingest token for the site, issued on the dashboard

## Install

### 1. Add the repository

The package isn't on Packagist, so tell Composer where to find it. In the consuming Laravel project's `composer.json`, add:

```json
{
    "repositories": [
        {
            "type": "vcs",
            "url": "https://github.com/bitpixelmy/traffic-beacon.git"
        }
    ]
}
```

Or run:

```bash
composer config repositories.traffic-beacon vcs https://github.com/bitpixelmy/traffic-beacon.git
```

### 2. Install the package

```bash
composer require bitpixel/traffic-beacon:^0.4.0
```

The repository is public, so no GitHub token or Composer authentication is needed.

## Configuration

Publish the config file:

```bash
php artisan vendor:publish --tag=traffic-beacon-config
```

This creates `config/traffic-beacon.php` in the consuming app, where you can also change the excluded paths, batch size and buffer cap.

In the dashboard, go to **Manage → Sites**, open the site and click **Issue token**. Copy the `.env` lines it shows; the token is shown once. Then add these values to the consuming Laravel app's `.env` file:

```env
TRAFFIC_BEACON_ENABLED=true
TRAFFIC_BEACON_ENDPOINT=https://your-dashboard-domain.com/ingest
TRAFFIC_BEACON_TOKEN=bpx_…
```

Optional settings:

```env
TRAFFIC_BEACON_FLUSH_INTERVAL=5
TRAFFIC_BEACON_SCHEDULE_FLUSH=false
TRAFFIC_BEACON_SAMPLE_RATE=1.0
TRAFFIC_BEACON_IGNORE_BOTS=true
TRAFFIC_BEACON_IP_HEADER=CF-Connecting-IP
TRAFFIC_BEACON_CACHE_STORE=redis
TRAFFIC_BEACON_SPOOL_PATH=/path/to/spool
TRAFFIC_BEACON_CAPTURE_EXCEPTIONS=true
TRAFFIC_BEACON_ISSUES_ENDPOINT=
TRAFFIC_BEACON_ISSUE_THROTTLE=10
```

Every setting:

| Env | Default | Purpose |
| --- | --- | --- |
| `TRAFFIC_BEACON_ENABLED` | `true` | Turn the beacon on or off without uninstalling it. Required. |
| `TRAFFIC_BEACON_ENDPOINT` | — | The dashboard's `/ingest` URL. Required. |
| `TRAFFIC_BEACON_TOKEN` | — | The site's ingest token. Required. |
| `TRAFFIC_BEACON_FLUSH_INTERVAL` | `5` | Seconds between sends. |
| `TRAFFIC_BEACON_SCHEDULE_FLUSH` | `false` | Also flush every 5 seconds from the scheduler. See below. |
| `TRAFFIC_BEACON_SAMPLE_RATE` | `1.0` | Fraction of requests to record. |
| `TRAFFIC_BEACON_IGNORE_BOTS` | `true` | Skip bots and requests without a user agent. |
| `TRAFFIC_BEACON_IP_HEADER` | — | Header with the real visitor IP, e.g. `CF-Connecting-IP`. |
| `TRAFFIC_BEACON_REAL_URLS` | `false` | Also report the path actually opened (`/posts/42`, no query string) for every request. |
| `TRAFFIC_BEACON_TRACK_USERS` | `false` | Also report the signed-in user (guard, ID, name, email, username). |
| `TRAFFIC_BEACON_USER_GUARDS` | every guard | Comma-separated guards to check, e.g. `web,admin`. |
| `TRAFFIC_BEACON_CACHE_STORE` | default store | The store checked for Redis. |
| `TRAFFIC_BEACON_SPOOL_PATH` | `storage/framework/cache/traffic-beacon` | Where the spool file lives when Redis isn't used. |
| `TRAFFIC_BEACON_CAPTURE_EXCEPTIONS` | `true` | Send the site's exceptions to the Issues tab. |
| `TRAFFIC_BEACON_ISSUES_ENDPOINT` | endpoint + `/issues` | Where exceptions are sent. |
| `TRAFFIC_BEACON_ISSUE_THROTTLE` | `10` | Seconds between reports of the same exception. `0` sends every one. |
| `TRAFFIC_BEACON_TRACK_JOBS` | `true` | Count the queued jobs the workers run, for the Jobs tab. |
| `TRAFFIC_BEACON_JOBS_FLUSH_INTERVAL` | `60` | Seconds between a worker's job counts. |
| `TRAFFIC_BEACON_TRACK_SCHEDULE` | `true` | Report the scheduler's tasks and runs, for the Jobs tab. |
| `TRAFFIC_BEACON_JOBS_ENDPOINT` | endpoint + `/jobs` | Where job counts are sent. |
| `TRAFFIC_BEACON_SCHEDULE_ENDPOINT` | endpoint + `/schedule` | Where the scheduler's reports are sent. |
| `TRAFFIC_BEACON_TRACK_SECURITY` | `true` | Report signs of an attack, for the Security page. See [below](#attack-detection). |
| `TRAFFIC_BEACON_SECURITY_ENDPOINT` | endpoint + `/security` | Where they are sent. |
| `TRAFFIC_BEACON_TRACK_PACKAGES` | `true` | Send the site's public Composer packages once a day. See [below](#installed-packages). |
| `TRAFFIC_BEACON_PACKAGES_ENDPOINT` | endpoint + `/packages` | Where they are sent. |

### 3. Check it

```bash
php artisan traffic-beacon:test
```

It checks that the beacon is on and that each of the dashboard's endpoints can be reached and takes the token. Nothing is reported.

### Scheduled flush (optional)

The scheduler isn't needed. Each request sends the buffer once `TRAFFIC_BEACON_FLUSH_INTERVAL` has passed since the last send, so on a quiet site a visit is usually sent straight away. Beacons only wait when they arrive within a few seconds of a send. They then go out with the next request after the interval. With Redis, they're lost if no request comes for 5 minutes.

To send those too, set `TRAFFIC_BEACON_SCHEDULE_FLUSH=true` and keep the site's scheduler running (`php artisan schedule:run` every minute). The beacon then flushes every 5 seconds from the scheduler. A task that repeats more often than once a minute keeps `schedule:run` running for the whole minute instead of exiting, which is why this is off by default. With spool files on several servers, it only flushes the server that runs the scheduler.

You can also send the buffer by hand with `php artisan traffic-beacon:flush`.

## Turning it on or off

Set `TRAFFIC_BEACON_ENABLED=false` in the site's `.env` to stop reporting, and `true` to start again. It also accepts `on`/`off`, `yes`/`no` and `1`/`0`. When off, the middleware isn't registered at all, so the beacon adds no work to requests.

The change takes effect on the next request. If the site caches its config (`php artisan config:cache`, which Forge runs on deploy), re-run that command or redeploy.

## Where beacons wait (Redis is optional)

| Site's cache store | Buffer | Notes |
| --- | --- | --- |
| Redis | A Redis list | Shared by all servers behind a load balancer. Set `TRAFFIC_BEACON_CACHE_STORE=redis` if Redis isn't the default store. |
| Anything else | A spool file on local disk | `storage/framework/cache/traffic-beacon`. One appended line per request. Each server flushes its own file. |

Both cost O(1) per request. The buffer is capped at `max_buffer` beacons.

## When the dashboard is down

- **Sending pauses** after a failure, for 15 seconds at first and up to a minute, so requests, jobs and scheduled tasks don't each wait for a timeout and the log isn't filled.
- **Crash, job and schedule reports are kept** as files in `TRAFFIC_BEACON_SPOOL_PATH` on each server, for up to 3 days and 20 MB, and sent once the dashboard is back. Each has an ID, so one the dashboard did take isn't counted twice (this needs a dashboard that knows the `X-Beacon-Report` header).
- **Traffic is best effort:** beacons wait in the buffer during a pause, but a batch that fails to send is dropped.
- **One bad report doesn't take others with it:** when the dashboard turns down a batch of crashes or job counts, they are sent one by one and only the bad ones are dropped.

## Real visitor IPs behind a proxy

The beacon uses `$request->ip()`, which is only the visitor's IP when Laravel trusts the proxy in front of the site. Otherwise every visitor appears to come from the proxy and lands in the wrong city on the globe.

- **Cloudflare**, either option:
  - Trust Cloudflare's IPs in the site, e.g. with a package like `monicahq/laravel-cloudflare`, or with `trustProxies(at: [...])` in `bootstrap/app.php`.
  - Or set `TRAFFIC_BEACON_IP_HEADER=CF-Connecting-IP`.

  Also turn on **Rules → Managed Transforms → Add visitor location headers**. The beacon then sends Cloudflare's own city and coordinates, and no IP lookup is needed. These headers are only used when the request came from a proxy Laravel trusts, or when `TRAFFIC_BEACON_IP_HEADER=CF-Connecting-IP`, so visitors can't fake them.
- **Load balancer or another proxy:** trust it with `trustProxies(at: '…')`, or set `TRAFFIC_BEACON_IP_HEADER=X-Forwarded-For`. The first address in the header is used.

> Only set `TRAFFIC_BEACON_IP_HEADER` when **every** request reaches the site through that proxy. Otherwise visitors can send the header themselves and fake their location.

## Signed-in users

Off by default. Turn it on to see which pages each signed-in user visited (Traffic → Users on the dashboard, admins only):

```dotenv
TRAFFIC_BEACON_TRACK_USERS=true
```

Each request made by a signed-in user then also names them: the guard, their ID, and their `name`, `email` and `username` where the user model has those attributes, plus the actual path they opened (`/orders/1042`). Guests send nothing extra.

- **Every guard** in `config/auth.php` is checked, in order, and the first with a signed-in user is used. To check only some, list them: `TRAFFIC_BEACON_USER_GUARDS=web,admin`.
- **Session guards** read the login from the session after the response has gone, so pages that never check auth are covered too. **Token guards** (API tokens, Sanctum) are only used when the request already authenticated with them.
- Signed-in users' requests carry both the route pattern (`/orders/{order}`) and the actual path (`/orders/1042`), never the query string. Guests' requests only carry the route pattern, unless `TRAFFIC_BEACON_REAL_URLS=true`. Route parameters that look secret (`{token}`, `{hash}`, `{signature}`, …) always stay placeholders, so password-reset and verification links never leave the site, and requests that matched no route send no real path.
- This is personal data. Mention it in the site's privacy policy. The dashboard keeps user visits for 30 days by default.

## What isn't recorded

- **Bots:** crawlers, link previewers (Facebook, WhatsApp, Slack and others), uptime monitors, Lighthouse, headless browsers, HTTP libraries such as curl, Guzzle and python-requests, and requests with no user agent. Set `TRAFFIC_BEACON_IGNORE_BOTS=false` to include them.
- **Background requests:** Livewire updates (`livewire/*`, `livewire-*`), Flux assets, broadcasting auth and Sanctum's CSRF cookie.
- **Tools:** health checks (`/up`), Horizon, Pulse, Telescope and Debugbar.
- **Odd methods:** HTTP methods other than GET, HEAD, POST, PUT, PATCH, DELETE and OPTIONS.

To change the exclusions, edit the `except` list in the published `config/traffic-beacon.php`.

## Crash reporting

Every exception the site's exception handler reports is also sent to the dashboard, where the **Issues** tab groups them by kind (the exception's class and where it was thrown), per site, with how often each happened. It uses the same endpoint and token as the traffic beacon, so a site that already sends traffic needs no new settings.

- **Only what the site would log.** Exceptions in the handler's `dontReport` list (404s, validation errors, expired sessions and so on) are skipped, and so is anything `report()` would skip.
- **Sent after the work is done:** after the response has gone out, after an artisan command, or between a queue worker's jobs. Fatal errors (out of memory, time limit) are sent straight away.
- **What's sent:** the exception's class, message, code, file and line, up to 50 stack frames (file, line and function, never their arguments), the lines of code around the app's own line closest to the throw (so an exception from inside `vendor/` shows the app code that led to it), up to 3 previous exceptions, and the PHP and Laravel versions, environment and hostname. For a request: its method, route, route name, URL **without the query string**, the signed-in user's ID and the user agent. For a command: its name, without arguments, and for a queued job its class. Headers, cookies, input and the session are never sent.
- **A crash storm costs one call.** The same exception is sent at most once every `TRAFFIC_BEACON_ISSUE_THROTTLE` seconds; the repeats in between are counted and sent with the next report, so the dashboard's occurrence counts stay right.
- **Secrets and query values stay out.** Route parameters that look secret (`{token}`, `{hash}`, …) stay placeholders in the URL. A failed database query is sent with `?` in place of its values, in its message and in the database's own error. Other exception messages are sent as they are, so don't put personal data in them.
- **It never breaks the site.** Reporting can't throw, and if the dashboard is down the reports are kept and [sent later](#when-the-dashboard-is-down).

### Reporting exceptions you handle

An exception the app catches and deals with itself never reaches the exception handler, so it isn't sent. To send it anyway, like `Nightwatch::report()`:

```php
use Bitpixel\TrafficBeacon\Facades\TrafficBeacon;

try {
    $gateway->charge($order);
} catch (PaymentFailed $exception) {
    TrafficBeacon::report($exception);

    return back()->with('error', 'Your card was declined.');
}
```

- It joins the same issue as that exception thrown unhandled, with the occurrence marked **Handled**.
- It's sent even when the handler wouldn't report it (a 404, a validation error), and it isn't written to the log. To log it as well, use Laravel's `report($exception)` instead, which the beacon picks up like any other reported exception.
- It's sent with the same throttle and at the same time as other reports, and does nothing when the beacon is off, crash reporting is off, or the site is running its tests.
- `TrafficBeacon` is also registered as an alias, so `\TrafficBeacon::report($e)` works without the `use` line.

Set `TRAFFIC_BEACON_CAPTURE_EXCEPTIONS=false` to keep the traffic beacon but stop sending exceptions. Turning the beacon off (`TRAFFIC_BEACON_ENABLED=false`) stops both.

## Jobs and scheduled tasks

From v0.2.0 the beacon also reports the work the site does in the background, for the dashboard's **Jobs** tab. Both are on by default and use the same endpoint and token.

- **Queued jobs:** each queue worker counts the jobs it runs, per job class, queue and minute: how many finished, failed for good, or failed and were released to try again, their total and longest duration, and how long they waited for a worker (from when a delayed job was due; retries count as no wait). Counts are sent between jobs, at most once per `TRAFFIC_BEACON_JOBS_FLUSH_INTERVAL` seconds, and when the worker stops. Only the job's class and timings are sent, never its payload. Jobs on the `sync` connection aren't counted.
- **Scheduled tasks:** when a task starts and when `schedule:run` ends, the scheduler sends the tasks in its schedule that run in this environment (name, cron expression, timezone) and how each run went (start, duration, exit code, and a failing exception's class and message). A task run in the background reports its exit code from `schedule:finish`. Tasks repeating within the minute are reported once per minute, with a count. Task output is never sent. If the dashboard is slow, reporting starts takes at most about a second or two per run, and the rest is sent when `schedule:run` ends.
- **What the dashboard does with it:** it alerts when jobs keep failing, a task fails, a task hasn't started when it should have, or the scheduler stops reporting.
- **Upgrading:** restart the queue workers (`php artisan queue:restart`) so they load the new code. Sites that published `config/traffic-beacon.php` should add the `track_jobs` and `track_schedule` keys, or republish it.

## Attack detection

From v0.3.0 the beacon also reports signs of an attack, for the dashboard's **Security** page. It only watches: it never blocks or changes a request, and checks each one after the visitor has their answer.

| Reported | When |
| --- | --- |
| Probing | A request for something only attackers look for, such as `/.env`, `/.git/config` or `/wp-login.php` |
| Injection | SQL, script or code injection, or `../` paths, in the address, user agent or referrer |
| Attack tools | A tool that names itself, such as sqlmap or Nikto |
| Scanning | 20 pages that don't exist, opened by one IP within 5 minutes |
| Password guessing | 10 failed sign-ins within 15 minutes, from one IP, or at one account from many IPs |
| Possible break-in | A password sign-in that works after 10 failed ones from the same IP |
| Many accounts, one IP | 10 different accounts signed in to with a password within an hour, from one IP |
| Guessing record numbers | 20 different numbered records, such as `/orders/42`, refused (403 or 404) to one IP within 10 minutes |
| Form flood | 10 sign-ups, or 10 password resets, from one IP within an hour |
| Admin sign-in | Every sign-in by an admin, once the site [says who they are](#admin-sign-ins) |

- **What is sent:** the kind of attack, IP, country (behind Cloudflare), method, status, path and time. Never the query string, a form's contents, a password or which account was tried. An admin's account is sent as a scrambled code that can't be turned back into a name or ID.
- **Below those limits nothing is sent,** so a mistyped password or a broken link stays on the site. They are in the `security` part of the published config.
- **Sign-ins** are seen through Laravel's own `Attempting`, `Failed` and `Login` events. A site that checks passwords by itself, without `Auth::attempt()`, isn't covered. Where a second step such as an emailed code follows the password, a break-in may not be recognised.
- **Only what reaches Laravel is seen.** Requests the web server answers by itself, such as existing files, aren't.
- **IPs are personal data,** so mention this in the site's privacy policy. Set [the real visitor IP](#real-visitor-ips-behind-a-proxy) first, or every attack seems to come from the proxy.

`TRAFFIC_BEACON_TRACK_SECURITY=false` turns it off.

### Admin sign-ins

The dashboard can alert when an admin signs in from a country they never signed in from before, which can mean a stolen password. Tell the beacon who the site's admins are, in the `boot()` method of `AppServiceProvider`:

```php
use App\Models\User;
use Bitpixel\TrafficBeacon\SecurityReporter;

SecurityReporter::adminsAre(fn (User $user): bool => $user->is_admin);
```

Without this, no admin sign-in is reported.

### Installed packages

From v0.4.0 the beacon sends the names and versions of the site's Composer packages once a day and after they change, so the dashboard can point out those with a known security hole. Only packages from packagist.org are sent: private ones, and those from another source, never are. `TRAFFIC_BEACON_TRACK_PACKAGES=false` turns it off.

### The dashboard's own checks

Once a day the dashboard opens a few addresses such as `/.env`, to check that the site doesn't give them away. It signs those requests, so the beacon doesn't report them as an attack or count them as traffic.

## Laravel Octane

The beacon also works under Laravel Octane: request duration is measured per request, not from when the worker started.

## Testing This Package

Inside this package repo:

```bash
composer install
vendor/bin/pest
```

The Redis tests run when a Redis server is reachable on `127.0.0.1:6379` (or `REDIS_HOST`/`REDIS_PORT`) and are skipped otherwise.

## License

Proprietary. This package is only for BitPixel's own sites. The repository is public so sites can install it without a GitHub token, but that doesn't grant a licence to use it anywhere else. See [LICENSE](LICENSE).

## Changelog

### v0.4.0
- **More signs of an attack:** one IP signing in to many accounts, guessing record numbers, and floods of sign-ups or password resets.
- **Admin sign-ins from a new country:** say who the site's admins are with `SecurityReporter::adminsAre()`.
- **Installed packages** are sent once a day, so the dashboard can point out those with a known security hole. `TRAFFIC_BEACON_TRACK_PACKAGES=false` turns it off.
- **The dashboard's own checks** for exposed files aren't reported as attacks.
- **Upgrading:** update the dashboard first; an older one turns the new reports away. A published config doesn't need changing.

### v0.3.0
- **Attack detection:** probing, injection, attack tools, scanning, password guessing and possible break-ins are reported to the dashboard's Security page. It only watches and never blocks. `TRAFFIC_BEACON_TRACK_SECURITY=false` turns it off.
- **Upgrading:** update the dashboard first; an older one has no Security page and turns the reports away. Attackers' IPs are sent, so mention it in the site's privacy policy. A published config doesn't need changing.

### v0.2.1
- **Privacy: no more secrets in crash reports.** The URL of a page that crashed keeps placeholders for secret route parameters, as traffic already did. Before, a crash on a password-reset page sent its token.
- **Privacy: failed queries are sent without their values.** Messages keep the SQL with `?` placeholders, and the values are taken out of the database's own error too. This also covers a failed scheduled task's error.
- **Crash, job and schedule reports survive a dashboard outage.** They are kept on disk and sent once it's back, instead of being dropped.
- **An outage costs the site next to nothing:** after a failure, sending pauses for 15 to 60 seconds.
- **One bad report no longer discards the others sent with it.** Text that isn't valid UTF-8 and names that are too long are also cleaned up first.
- **Waiting time of delayed jobs is right:** it counts from when the job was due, and a long delay no longer gets a batch of counts turned away.
- **Jobs that time out and are retried are counted.**
- **Workers send job counts once a minute** instead of every 5 seconds (`TRAFFIC_BEACON_JOBS_FLUSH_INTERVAL`), so many workers don't reach the dashboard's rate limit.
- **A slow dashboard can't hold up scheduled tasks** for more than a second or two.
- **A crash in a queued job names the job.**
- **More bots are skipped:** Scrapy, aiohttp, Perplexity, Meta's crawler, Censys, zgrab and other scanners.
- **New command:** `php artisan traffic-beacon:test` checks a site's setup.
- **Upgrading:** update the dashboard first, so it recognises reports sent twice. Then update the site and restart its queue workers (`php artisan queue:restart`). A published config doesn't need changing.

### v0.2.0
- **Queued jobs:** queue workers count the jobs they run, per job class, queue and minute (finished, failed, retried, duration and time waiting), and send the counts to the dashboard's Jobs tab. `TRAFFIC_BEACON_TRACK_JOBS=false` turns it off.
- **Scheduled tasks:** the scheduler reports its tasks and each run (start, duration, exit code, error), so the dashboard can alert on failed or missed tasks and a stopped scheduler. `TRAFFIC_BEACON_TRACK_SCHEDULE=false` turns it off.
- **Upgrading:** needs a dashboard with the Jobs tab. Restart the queue workers after updating, and add the `track_jobs` and `track_schedule` keys to a published config.

### v0.1.9
- **Real URLs (opt-in):** with `TRAFFIC_BEACON_REAL_URLS=true`, every request also reports the path actually opened (`/posts/42`, never the query string) next to its route pattern, for the dashboard's recent requests list. Off by default. Dashboards older than this release ignore it.
- **Secrets stay out:** real paths are built from the matched route, so parameters that look secret (`{token}`, `{hash}`, `{signature}`, `{code}`, `{key}`, `{password}`) stay placeholders, and requests that matched no route send no real path. This also applies to signed-in users' requests.
- **Upgrading:** sites that published `config/traffic-beacon.php` should add the new `real_urls` key, or republish it.

### v0.1.8
- **Actual paths for signed-in users:** with user tracking on, a signed-in user's request also reports the path they actually opened (`/orders/1042`, without the query string), so Traffic → Users shows which record they looked at. Guests' requests still only report the route pattern. Dashboards older than this release ignore it.

### v0.1.7
- **Signed-in users (opt-in):** with `TRAFFIC_BEACON_TRACK_USERS=true`, requests by a signed-in user on any guard in `config/auth.php` also report the guard, the user's ID, name, email and username, for the dashboard's Traffic → Users. `TRAFFIC_BEACON_USER_GUARDS` limits the guards checked.
- **Upgrading:** sites that published `config/traffic-beacon.php` should add the new `users` key, or republish it. Dashboards older than this release ignore the user and keep accepting batches.

### v0.1.6
- **Report handled exceptions:** `TrafficBeacon::report($exception)` sends an exception the app caught itself, marked as handled.
- **Crash reporting:** exceptions the site reports are sent to the dashboard's new Issues tab, with their stack trace and the request's route and URL (without the query string). On by default; turn it off with `TRAFFIC_BEACON_CAPTURE_EXCEPTIONS=false`. Needs a dashboard that has the Issues tab; an older one turns the reports away, which only logs a warning.

### v0.1.5
- **The scheduled flush is now optional and off by default.** Set `TRAFFIC_BEACON_SCHEDULE_FLUSH=true` to turn it back on. Each request already sends the buffer once the flush interval has passed, so the scheduler only catches the last few beacons before traffic goes quiet. Turning it off also stops `schedule:run` from staying alive for the whole minute. The `traffic-beacon:flush` command is still available.

### v0.1.4
- **Supports Guzzle 8:** the package now allows `guzzlehttp/guzzle` `^7.8|^8.0`, so Laravel 13 sites can use Guzzle 8. Laravel 12 sites keep Guzzle 7.

### v0.1.3
- **A dashboard outage no longer ties up a worker:** a flush stops at the first failed batch instead of waiting out a timeout for each one.
- **The scheduled flush can't get stuck:** its overlap lock now expires after a minute, not 24 hours.
- **Redis buffer works on any Redis version and client:** pushing and taking beacons are single atomic Lua scripts, so Redis 6.2 is no longer needed.
- **Cloudflare location headers are only trusted when the request really came through Cloudflare**, so visitors can't fake their location.
- **`traffic-beacon:flush` reports dropped beacons** and exits with a failure when the dashboard rejects them.
- **No more lost beacons in the spool file:** an append that a flush overtakes between opening and locking the file now retries on the new file instead of writing to one that has already been sent.
- **A full spool drops the oldest beacons, not the newest:** it is moved aside as an overflow file, so it uses at most twice the cap on disk.
- **The scheduled flush is much cheaper:** it runs inside `schedule:run` instead of starting the app as an artisan command 12 times a minute.
- **Requires `laravel/framework` and `guzzlehttp/guzzle`** instead of separate `illuminate/*` packages, matching what the package actually uses.

### v0.1.2
- **`TRAFFIC_BEACON_ENABLED` accepts more values:** `on`/`off`, `yes`/`no` and `1`/`0`, not just `true`/`false`. Anything unrecognised turns it off.

### v0.1.1
- **Without Redis**, beacons now go to an append-only spool file instead of a locked array in the cache, so sites without Redis can handle real traffic.
- **New `TRAFFIC_BEACON_IP_HEADER` option** for the real visitor IP behind Cloudflare or a load balancer.
- **Bots, uptime monitors and HTTP libraries are skipped by default**, and so are Livewire update requests, Flux assets, broadcasting auth and Sanctum's CSRF cookie.
- **Request duration is correct under Laravel Octane.**
- **Upgrading:** sites that published `config/traffic-beacon.php` should republish it, or add the new `except` entries and the new keys by hand.

### v0.1.0
- First release.
