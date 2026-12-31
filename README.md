# Watchtower Laravel

[![Latest Version on Packagist](https://img.shields.io/packagist/v/phattarachai/watchtower-laravel.svg?style=flat-square)](https://packagist.org/packages/phattarachai/watchtower-laravel)
[![Tests](https://img.shields.io/github/actions/workflow/status/phattarachai/watchtower-laravel/run-tests.yml?branch=main&label=tests&style=flat-square)](https://github.com/phattarachai/watchtower-laravel/actions/workflows/run-tests.yml?query=branch%3Amain)
[![Code Style](https://img.shields.io/github/actions/workflow/status/phattarachai/watchtower-laravel/fix-php-code-style-issues.yml?branch=main&label=code%20style&style=flat-square)](https://github.com/phattarachai/watchtower-laravel/actions/workflows/fix-php-code-style-issues.yml?query=branch%3Amain)
[![PHP Version](https://img.shields.io/packagist/dependency-v/phattarachai/watchtower-laravel/php?style=flat-square&label=php&logo=php&logoColor=white)](https://packagist.org/packages/phattarachai/watchtower-laravel)
![Laravel Version](https://img.shields.io/badge/laravel-12%20%7C%2013-FF2D20?style=flat-square&logo=laravel&logoColor=white)
[![Total Downloads](https://img.shields.io/packagist/dt/phattarachai/watchtower-laravel.svg?style=flat-square)](https://packagist.org/packages/phattarachai/watchtower-laravel)

Sentry-compatible error tracking that runs inside your own Laravel app. In **standalone mode** the app keeps its
exceptions in its own `watchtower_*` tables, takes events from the stock Sentry SDKs on its own ingest endpoint,
shows them in an issue inbox at `/watchtower`, emails alerts, and serves an MCP server so Claude Code can triage
issues in the conversation. You don't need a second server or a SaaS account.

Reporting goes through the official [`sentry/sentry-laravel`](https://github.com/getsentry/sentry-laravel) and
`@sentry/browser` SDKs, so anything that speaks the Sentry protocol can report here too.

## Requirements

- PHP 8.4+
- Laravel 12 or 13
- A database for the `watchtower_*` tables (SQLite, MySQL and Postgres all work)
- A queue worker in production. The `sync` queue works, but then each event is processed during the request that
  reported it.
- [`laravel/mcp`](https://github.com/laravel/mcp), optional, for the MCP server

The bundled issue UI is an Inertia page, so it needs an **Inertia + React** host:

- `inertiajs/inertia-laravel` (^2.0 or ^3.0) with `@inertiajs/react` and React
- Tailwind CSS v4 through Vite. The UI compiles its own stylesheet (`resources/css/watchtower.css`) with every
  class under the `tw:` prefix, so it never collides with the app's classes, and the app's Tailwind config isn't
  touched.
- The `@watchtower` alias in `vite.config.{js,ts}`

`inertiajs/inertia-laravel` is suggested, not required. **Livewire, Filament and Blade apps** can use everything
except the bundled UI page: standalone ingest, self-capture, alerts and the MCP server, as well as relay mode. Set
`WATCHTOWER_UI_ENABLED=false` and triage through MCP.

## Install

```bash
composer require phattarachai/watchtower-laravel
php artisan watchtower:install --standalone
```

The install command:

1. Writes `WATCHTOWER_MODE=standalone` and runs `php artisan migrate --force` to create the `watchtower_*` tables.
2. Creates the first project (named after `APP_NAME`) and points `SENTRY_LARAVEL_DSN` at its DSN.
3. Asks whether to send PII (`SENTRY_SEND_DEFAULT_PII`, off by default), adds breadcrumb env keys, and patches
   `bootstrap/app.php` to call `Sentry\Laravel\Integration::handles($exceptions)` inside `withExceptions(...)`.
4. Publishes `config/watchtower.php`.
5. With Inertia installed: publishes `resources/js/pages/Watchtower.jsx` (`.tsx` in a TypeScript app), adds the
   `@watchtower` Vite alias and writes `resources/css/watchtower.css`. Without Inertia it skips these files and
   tells you how to add the UI later.
6. With a Vite config: writes `VITE_SENTRY_DSN`, `VITE_SENTRY_TUNNEL` and `VITE_SENTRY_ENVIRONMENT` and publishes
   the browser helper (see [Browser errors](#browser-errors)).
7. If the `claude` (Claude Code) CLI is on PATH, registers the app's MCP server in a project-scoped `.mcp.json`.
   Pass `--no-mcp` to skip.

Re-running it is safe. Pass `--dry-run` to preview the changes.

If your project doesn't use the default layout, these are the two build-tool edits the package can't make for you:

```js
// vite.config.js
resolve: {
    alias: {
        '@watchtower': './vendor/phattarachai/watchtower-laravel/resources/js/watchtower',
    },
},
```

```css
/* resources/css/watchtower.css (imported by the published page) */
@import 'tailwindcss' prefix(tw) source(none);
@source '../../vendor/phattarachai/watchtower-laravel/resources/js/watchtower/**/*.jsx';
@custom-variant dark (&:where(.dark, .dark *));
```

Only the page stub is copied into your app. The module itself is loaded through the alias, so you never have a
second copy that drifts out of date.

The UI follows your app's dark mode: it turns dark when an ancestor has the `.dark` class, which is how the Laravel
starter kits do it. Set `WATCHTOWER_UI_THEME=light` or `dark` to pin it. Writes send the `csrf-token` meta tag when
your layout has one, and otherwise the `XSRF-TOKEN` cookie that Laravel sets on every `web` response, so a layout
without the meta tag (the React starter kit's) works as-is.

## Authorize the UI

In the `local` environment the UI is open. Everywhere else, grant access from a service provider:

```php
use Phattarachai\WatchtowerLaravel\Watchtower;

Watchtower::auth(fn ($request): bool => $request->user()?->isAdmin() === true);
```

Or define a `viewWatchtower` gate instead. A guest who fails the check is redirected to the `login` route
(`WATCHTOWER_UI_LOGIN_ROUTE`). A signed-in user who fails it gets a 403.

## Check the install

```bash
php artisan watchtower:doctor
```

The doctor checks the tables, the routes, the UI wiring (Inertia, the page stub, the Vite alias, the Tailwind
lines), the mailer, the queue and Horizon, Redis memory, the MCP server, the self-capture path and the Session Replay
setting. Anything missing
is reported by name. It exits non-zero while something still needs fixing, so you can run it in CI.

## Commands

| Command                                     | Purpose                                                             |
| ------------------------------------------- | ------------------------------------------------------------------- |
| `watchtower:doctor`                         | Report every host-app requirement, green or red.                    |
| `watchtower:project list`                   | Projects with masked keys and full DSNs.                            |
| `watchtower:project create "Name"`          | New project; prints its DSN. `--platform=` to override `laravel`.   |
| `watchtower:project rotate-key {id\|slug}`  | Issue a fresh public key.                                           |
| `watchtower:project mcp-token {id\|slug}`   | Mint (or replace) the project's MCP token; shown once.              |
| `watchtower:read-token {list\|create\|revoke}` | Tokens for the [read API](#read-api).                            |
| `watchtower:project activate/deactivate`    | Stop or resume accepting events for one project.                    |
| `watchtower:prune`                          | Drop events past retention (scheduled daily on its own).            |
| `watchtower:test`                           | Print the resolved config and send a test exception and envelope.  |

A project is anything that reports here. The first one is this app. Other services (a WordPress site, a Next.js
frontend, a worker on another box) get a project each, and their stock Sentry SDK reports to that project's DSN:
`https://{public_key}@your-app.test/watchtower/{project_id}`. The SDK adds `/api/{project_id}/envelope/` itself,
so the DSN has no `api` segment of its own.

## Self-capture

By default this app's own exceptions never leave the process. The Sentry SDK's HTTP transport is swapped for an
in-process one that hands the serialized envelope straight to the ingest pipeline, with `before_send` scrubbing
still applied. Set `WATCHTOWER_SELF_CAPTURE=loopback` to keep the SDK's HTTP transport (events then travel over the
network back into this app's ingest route), or `false` to turn self-capture off.

Watchtower never self-captures its own queue failures. Anything a worker reports while running or failing a
`ProcessEventJob` or `ForwardEnvelope` is dropped, so a failing job can't re-queue itself as a new event.

## Browser errors

The browser SDK posts to your own origin at `/api/watchtower-relay`, so ad blockers that strip Sentry traffic
don't catch it. In standalone mode that route ingests the envelope locally.

`watchtower:install` publishes a small helper to `resources/js/vendor/watchtower.js`, plus the two `beforeSend` rule
files it imports: `resources/js/vendor/livewire.js` (Livewire noise) and `resources/js/vendor/noise.js` (crawlers and
chunk loads). The helper wraps `Sentry.init(...)` with Watchtower's defaults: the same-origin tunnel, no PII, and
`denyUrls` for browser extensions. It drops events from crawlers (Googlebot, GoogleOther, bingbot, …), and sends every
failed load of a code-split chunk (`Failed to fetch dynamically imported module: …/Show-<hash>.js` and the Safari and
Firefox wording) under one fingerprint, so a deploy doesn't open one issue per old chunk hash. It also passes the
`<meta name="watchtower-user-*">` tags to `Sentry.setUser(...)`. Call it once per Vite entry:

```js
import { initWatchtower } from './vendor/watchtower.js';

initWatchtower();
```

Then add the directive that emits the user meta tags to your root Blade layout's `<head>`:

```blade
@watchtowerUser
```

Filament panels skip the root layout, so register a render hook there instead:

```php
$panel->renderHook(
    PanelsRenderHook::HEAD_END,
    fn (): string => Blade::render('@watchtowerUser'),
);
```

Publish the view with `php artisan vendor:publish --tag=watchtower-views` to customize it.

## Production

Every ingest path (HTTP, the browser route and self-capture) shares a per-project budget
(`WATCHTOWER_RATE_LIMIT_PER_MIN`) and a per-issue one (`WATCHTOWER_RATE_LIMIT_PER_FINGERPRINT_PER_MIN`). Events over
budget are counted on their issue but not queued. Once `WATCHTOWER_MAX_QUEUE_DEPTH` jobs are waiting, new events are
counted instead of queued. Each event is scrubbed (SQL row values included) and trimmed to
`WATCHTOWER_MAX_EVENT_BYTES` (200 KB) before it is queued, by the pipeline in
[`phattarachai/watchtower-core`](https://github.com/phattarachai/watchtower-core).

On Redis and Horizon, give events a dedicated queue. Add the supervisor first, then point Watchtower at it:

```php
// config/horizon.php → 'defaults' (and list it under each environment)
'app-supervisor-watchtower' => [
    'connection' => 'redis',
    'queue' => ['watchtower'],
    'maxProcesses' => 1,
    'tries' => 3,
    'timeout' => 60,
],
```

```dotenv
WATCHTOWER_QUEUE_NAME=watchtower
```

`watchtower:doctor` fails if no Horizon supervisor consumes that queue, and warns about a Redis with no memory cap or
one that evicts keys. Cap Redis (`maxmemory 1gb`, `maxmemory-policy noeviction`) so a runaway makes writes fail
instead of getting Redis OOM-killed. The bundled skill's `reference.md` has the full Horizon block and a triage
runbook for a queue that is already flooded.

Alert mail is queued on the same connection and queue, so the worker has to be running for alerts to go out. Rules
are set per project in the UI (Alerts) and go to the addresses listed on each rule.

## MCP

Install `laravel/mcp` and the server is mounted at `/{prefix}/mcp`. It authenticates with a project's MCP token, as
`Authorization: Bearer {token}` or `?api_key=`, and every tool is scoped to that project:
`list_issues`, `get_issue`, `list_events`, `get_event`, `get_stats`, `resolve_issue`, `ignore_issue`,
`unresolve_issue`, `snooze_issue`.

```json
{
    "mcpServers": {
        "watchtower": {
            "type": "http",
            "url": "https://your-app.test/watchtower/mcp",
            "headers": { "Authorization": "Bearer ${WATCHTOWER_MCP_TOKEN}" }
        }
    }
}
```

`watchtower:install` mints the first project's token, prints it once, and merges this entry into the committed
`.mcp.json`, keeping any servers already there (`--no-mcp` skips it). Mint or replace a token with `watchtower:project mcp-token {id|slug}`; only its hash is stored. Export it as
`WATCHTOWER_MCP_TOKEN` in the shell Claude Code starts from: `.mcp.json` keeps the variable name, never the token.

The public key in a DSN ships to every browser, so it is not a read credential. Until you set
`WATCHTOWER_MCP_LEGACY_KEYS=false`, the server still accepts it with a logged deprecation, so upgrading never breaks an
existing `.mcp.json`. The default flips to `false` in the next major release.

## Read API

A tool that collects errors, such as a nightly fixer, should not hold an MCP token: that one can also resolve and
ignore issues, and reads whole events. Set `WATCHTOWER_READ_API_ENABLED=true`, run `php artisan migrate`, and give the
tool a read token instead:

```bash
php artisan watchtower:read-token create fixer --project=shop --project=storefront --days=90   # shown once
php artisan watchtower:read-token list                                                         # expiry, last use, IP
php artisan watchtower:read-token revoke 1
```

```bash
curl -H "Authorization: Bearer $READ_TOKEN" "https://your-app.test/watchtower/api/v1/fix-candidates?since_hours=24"
```

It answers the unresolved `error` and `fatal` issues last seen in the window (at most 168 hours, 100 issues) of the
projects the token names, loudest first: title, counts, environment, permalink, and a prompt with the stack trace.

- `GET` only, header only, 30 requests a minute. Tokens are stored as hashes and always expire (365 days at most).
- A read token does not open the MCP server, and a DSN key or an MCP token does not open the read API.
- Users, cookies, headers, request bodies, query strings and breadcrumbs are never sent. Emails, phone numbers and long
  digit runs in messages are masked. An exception message can still quote other data, so treat the answer as internal.
- Anyone can send an event with a browser DSN. Treat titles and messages as untrusted text, above all in an AI prompt.

## Relay and dual mode

The package can also report to a separate, central **Watchtower server**, a self-hosted instance that collects
events from many apps. These modes are for teams that run one:

- **`relay`** (the default when you install without `--standalone`): the app has no tables or UI. The backend SDK
  reports to the server's DSN, and the browser route `/api/watchtower-relay` forwards envelopes to
  `/api/watchtower-relay` on that server.
- **`dual`**: standalone, plus browser envelopes are also forwarded to the central server.

```bash
php artisan watchtower:install --dsn=https://{public_key}@watchtower.example.com/42
php artisan watchtower:install --mode=dual --dsn=https://{public_key}@watchtower.example.com/42
```

The server can also be another app's **standalone** install, so several apps share one inbox: create a project for each
there (`watchtower:project create "Shop"`) and give each app the DSN it prints, prefix included
(`https://{key}@{host}/watchtower/{id}`). The browser relay then posts to that project's ingest endpoint.

The browser relay forwards to an endpoint that only a Watchtower has, so a relay DSN can't point at sentry.io or another
Sentry host. To report to Sentry itself, use `sentry/sentry-laravel` on its own.

Set `WATCHTOWER_RELAY_ASYNC=true` to forward through a queued `ForwardEnvelope` job. The relay then returns
`202 {"queued": true}` straight away, and the worker does the upstream POST. An unreachable upstream or a 5xx is
retried twice with backoff. A 4xx (including 429) is dropped. After the last attempt the failure is logged and the
job completes, so an outage never leaves envelope bodies in `failed_jobs`.

### Session Replay

The browser SDK can also record a Session Replay, a masked recording of the page played back next to the issue. In
`relay` mode the central Watchtower stores it; in `standalone` mode this package stores it on a filesystem disk and plays
it in its own UI (see [Replays in standalone mode](#replays-in-standalone-mode)). It is off by default. Turn on the
project's replay switch (on the central server, or in Settings → Projects / `watchtower:project replays-on` in
standalone), then set a rate:

```dotenv
WATCHTOWER_REPLAY_ON_ERROR_SAMPLE_RATE=1.0   # keep the minute before an error
WATCHTOWER_REPLAY_SESSION_SAMPLE_RATE=0      # share of all visits recorded from the start
```

After upgrading, re-publish the browser helper: `php artisan vendor:publish --tag=watchtower-js --force`.

- `@watchtowerUser` (and the Filament render hook that renders it) adds `<meta name="watchtower-replay">` with the rates.
  `initWatchtower()` loads the replay code as a separate chunk only when that tag is present, so an app with both rates
  at 0 downloads none of it.
- The recording masks all text and inputs and blocks media (the SDK defaults), and also masks Livewire's
  `wire:snapshot` / `wire:effects` and Inertia's `data-page` attributes, which hold the page's server state.
  **Never loosen `maskAllText` or `maskAllInputs`, never add `unmask` selectors, and keep `networkDetailAllowUrls`
  empty in a customer-facing app.**
- While a replay runs, same-origin `fetch` and XHR requests (Livewire, Inertia, axios) carry
  `X-Watchtower-Replay-Id`. `WatchtowerUserContext` puts it on the PHP event as the `replayId` tag, so a server error
  links to the replay. A response of 500 or more flushes the replay, so an on-error replay is kept even when the browser
  threw nothing. 419 and 422 never do.
- Veto routes or users with a callback. It runs on every full page load. An Inertia or `wire:navigate` visit keeps
  recording until the next full load:

  ```php
  Watchtower::recordReplaysWhen(fn (Request $request): bool => ! $request->routeIs('checkout.*', 'consent.*'));
  ```

  The callback may also answer a `ReplayMode` (or its string value) to pick the kind of recording per request:
  `ReplayMode::Buffer` (`'buffer'`) keeps only the minute before an error, `ReplayMode::Session` (`'session'`) records
  the whole visit, `ReplayMode::Off` (`'off'`, `false`, `null`) records nothing. `true` keeps the configured rates.

  ```php
  use Phattarachai\WatchtowerLaravel\Replay\ReplayContext;
  use Phattarachai\WatchtowerLaravel\Replay\ReplayMode;

  Watchtower::recordReplaysWhen(function (Request $request, ?ReplayContext $replay): ReplayMode {
      if ($request->user()?->isBetaTester()) {
          return ReplayMode::Session;
      }

      return Feature::active('replay-on-error') ? ReplayMode::Buffer : ReplayMode::Off;
  });
  ```

- The relay forwards replay segments synchronously even with `WATCHTOWER_RELAY_ASYNC=true`, so they never sit in your
  queue, and passes their bytes through as received. A segment can be up to 5 MB: set nginx `client_max_body_size` and
  PHP `post_max_size` to at least `5M`.
- `dual` never starts a replay. Its embedded server answers replay envelopes with
  `429` + `X-Sentry-Rate-Limits: 3600:replay:project`, which stops the SDK recording without touching error events.
  `watchtower:doctor` warns when a rate is set in that mode.

#### Replays in standalone mode

The embedded server stores each segment verbatim (the SDK's zlib bytes) on a Laravel filesystem disk, under
`{path}/{project_id}/{date}/{replay_id}/{segment}`. Rows go to `watchtower_replays` and `watchtower_replay_segments`;
no replay bytes ever pass through your queue, Redis or cache. Run `php artisan migrate` after upgrading.

```dotenv
WATCHTOWER_REPLAY_DISK=s3            # any disk in config/filesystems.php; keep it private
WATCHTOWER_REPLAY_PATH=replays       # prefix inside the disk
WATCHTOWER_REPLAY_RETENTION_DAYS=30  # watchtower:prune deletes the objects with their rows
```

- **The project switch decides first.** With it off, a segment gets `429` + `3600:replay:project` (`replays_disabled`).
- **Then your callback, per segment.** It receives the request and a `ReplayContext` (project, replay id, segment id,
  `buffer`/`session` type, the SDK's user and URLs). `Off` → `429` + `3600:replay:project` (`replay_not_recorded`),
  so turning a flag off stops running replays within one segment. A mode that doesn't allow this type (a `session`
  replay while you answer `Buffer`) → `403` (`replay_mode_refused`), which ends only that replay.
- **Replay segments have their own per-minute budget** (`server.replay.rate_limit_per_min`, 600) and never spend the
  error budget. Over it → `429` + `60:replay:project`.
- **Caps** per project replay: `max_segment_bytes` (5 MB), `max_replay_bytes` (50 MB) and `max_segments` (1000). The
  segment that crosses one gets `413` and the replay is marked truncated. A disk that refuses the write → `503`, and
  no row is kept.
- **Linking.** An error event that carries the `replayId` tag (browser errors in a replay, and PHP errors on requests
  that sent `X-Watchtower-Replay-Id`) links to the replay. The issue page plays the linked replay from 5 seconds before
  the error; **Replays** in the nav lists every replay with filters for project, kind and user.
- **The player** is a vendored `@sentry/rrweb-player` build served by the package from behind the UI gate, so the host
  needs no npm package and no CDN. Segments are fetched one by one and inflated in the browser.
- Allow 5 MB request bodies on the ingest route: nginx `client_max_body_size` and PHP `post_max_size` at least `5M`.

## Configuration

| Env key                       | Default                     | Purpose                                                          |
| ----------------------------- | --------------------------- | ---------------------------------------------------------------- |
| `WATCHTOWER_MODE`             | `relay`                     | `standalone`, `relay` or `dual`. Install writes it.              |
| `WATCHTOWER_DSN`              | falls back to `SENTRY_LARAVEL_DSN` | Central server DSN (relay/dual): `https://{key}@{host}/{numeric-project-id}`. |
| `WATCHTOWER_PATH`             | `watchtower`                | URL prefix for the ingest, UI and MCP endpoints.                 |
| `WATCHTOWER_DB_CONNECTION`    | _(default connection)_      | Connection the `watchtower_*` tables live on.                    |
| `WATCHTOWER_RETENTION_DAYS`   | `90`                        | Event retention; a project row may override it.                  |
| `WATCHTOWER_SELF_CAPTURE`     | `transport`                 | `transport`, `loopback` or `false`.                              |
| `WATCHTOWER_UI_ENABLED`       | `true`                      | Mount the issue UI (also needs `inertiajs/inertia-laravel`).     |
| `WATCHTOWER_UI_DOMAIN`        | _(none)_                    | Serve the UI only on this domain.                                |
| `WATCHTOWER_UI_LOGIN_ROUTE`   | `login`                     | Route name or URL guests are redirected to; empty 403s instead.  |
| `WATCHTOWER_UI_THEME`         | `auto`                      | `auto` goes dark under the host's `.dark` class; `light` or `dark` pins it. |
| `WATCHTOWER_MCP_ENABLED`      | `true`                      | Mount the MCP server (needs `laravel/mcp`).                      |
| `WATCHTOWER_MCP_LEGACY_KEYS`  | `true`                      | Also accept a project's public DSN key on the MCP server (deprecated). |
| `WATCHTOWER_READ_API_ENABLED` | `false`                    | Serve the read-only [fix-candidates endpoint](#read-api).        |
| `WATCHTOWER_QUEUE_CONNECTION` | _(default connection)_      | Queue connection for `ProcessEventJob` and alert mail.           |
| `WATCHTOWER_QUEUE_NAME`       | _(default queue)_           | Queue for `ProcessEventJob` and alert mail. Recommended: `watchtower`. |
| `WATCHTOWER_RATE_LIMIT_PER_MIN` | `300`                     | Events per minute per project, on every ingest path.             |
| `WATCHTOWER_RATE_LIMIT_PER_FINGERPRINT_PER_MIN` | `20`      | Events per minute per issue; the rest are counted, not stored.   |
| `WATCHTOWER_MAX_PAYLOAD_BYTES` | `1048576`                  | Largest envelope body accepted, as sent.                         |
| `WATCHTOWER_MAX_EVENT_BYTES`  | `200000`                    | Events are trimmed to this JSON size before being queued.        |
| `WATCHTOWER_MAX_STRING_BYTES` | `8192`                      | Cap on any single string in an event.                            |
| `WATCHTOWER_MAX_QUEUE_DEPTH`  | `5000`                      | Past this many waiting jobs, events are counted, not queued.     |
| `WATCHTOWER_DROP_BOT_EVENTS`  | `true`                      | Drop browser events whose User-Agent is a crawler, for clients older than the SDK-side filter. |
| `WATCHTOWER_REDACT_SQL_VALUES` | `true`                     | Strip row values from SQL error messages and query breadcrumbs.  |
| `WATCHTOWER_USER_CONTEXT`     | `true`                      | Attach the signed-in user to events (middleware on `web`/`api`). |
| `WATCHTOWER_USER_CONTEXT_GUARDS` | `auto`                   | `auto` tries every guard; or a comma list (`admin,web`) in priority order. |
| `WATCHTOWER_BEFORE_SEND`      | `true`                      | Drop framework noise (validation, auth, 404, CSRF) and scrub secrets before an event leaves the SDK. |
| `WATCHTOWER_RELAY_ENABLED`    | `true`                      | Register the browser route on boot.                              |
| `WATCHTOWER_RELAY_PATH`       | `/api/watchtower-relay`     | Browser route path (must live under `/api/`).                    |
| `WATCHTOWER_RELAY_TIMEOUT`    | `5`                         | Upstream request timeout (seconds), relay/dual.                  |
| `WATCHTOWER_RELAY_ASYNC`      | `false`                     | Forward envelopes through a queued job instead of inline.        |
| `WATCHTOWER_RELAY_QUEUE`      | _(default queue)_           | Queue name when async is on.                                     |
| `WATCHTOWER_VERIFY_SSL`       | `true`                      | Verify the upstream TLS certificate.                             |
| `WATCHTOWER_CONNECT_TIMEOUT`  | `3`                         | Guzzle connect timeout (seconds).                                |
| `WATCHTOWER_FORWARD_GZIP`     | `true`                      | gzip uncompressed envelopes (≥ 1 KB) before forwarding upstream. |
| `WATCHTOWER_REPLAY_SESSION_SAMPLE_RATE` | `0`               | Share of visits recorded as a Session Replay, 0..1 (relay and standalone). |
| `WATCHTOWER_REPLAY_ON_ERROR_SAMPLE_RATE` | `0`              | Share of errors that keep the replay leading up to them, 0..1 (relay and standalone). |
| `WATCHTOWER_REPLAY_DISK`      | `local`                     | Filesystem disk standalone mode stores replay segments on.       |
| `WATCHTOWER_REPLAY_PATH`      | `watchtower/replays`        | Prefix for replay segments inside that disk.                     |
| `WATCHTOWER_REPLAY_RETENTION_DAYS` | `30`                   | Days a replay is kept after its last segment (standalone).       |

The ignored exceptions, the scrubbed keys and the user fields sent are arrays in `config/watchtower.php`.

### Secrets in URLs

The SDK filter also scrubs `request.url` and `request.query_string`, on error events and on sampled transactions.
A query value whose key is in `before_send.scrub_keys` becomes `[Filtered]` (`?token=abc` → `?token=[Filtered]`),
and so does a signed URL's `signature`. A secret in the URL path, such as a feed token that has to sit in the link
because the client can't send headers, needs a regex in `before_send.scrub_url_patterns`. Each match is replaced,
so use `\K` to keep the prefix:

```php
'before_send' => [
    // …
    'scrub_url_patterns' => [
        '#/feeds/\K[^/?]+#', // /feeds/s3cr3t/orders.csv → /feeds/[Filtered]/orders.csv
    ],
],
```

The list ships empty. A pattern that fails to compile filters the whole URL instead of letting it through.

## Upgrading

```bash
composer update phattarachai/watchtower-laravel
php artisan vendor:publish --tag=watchtower-inertia --force
php artisan watchtower:doctor
```

You don't need to re-publish `config/watchtower.php`. A key your published file predates is read from the
package defaults, at any depth, so a new env key such as `WATCHTOWER_UI_THEME` works as soon as you set it. A list
you published (scrubbed keys, ignored exceptions) stays exactly as you wrote it.

Do re-publish the page stub after an upgrade that changes it (see [CHANGELOG.md](CHANGELOG.md)). It overwrites
`resources/js/pages/Watchtower.tsx` in a TypeScript app and `Watchtower.jsx` otherwise. `watchtower:doctor` warns
when both files exist.

## Troubleshooting

The package ships a Laravel Boost skill that covers install, verification, triage and the MCP server. Install it
into your Claude skills with `php artisan boost:install --skills`, or read it at
`vendor/phattarachai/watchtower-laravel/resources/boost/skills/watchtower-error-tracking/reference.md`.

On a relay host the skill can also connect a repo to a central Watchtower on its own (`connect.md`: host and project
from `.env`, `$WATCHTOWER_URL` and your token, then a project-scoped `.mcp.json`), sweep the production inbox
(`sweep.md`), and watch production after a deploy (`/watchtower-error-tracking watch 2h`, `watch.md`): a self-paced
loop that reports only new or recurring issues, notifies you of real bugs, and can fix and ship them if you allow it.
`watchtower:doctor` warns when `.mcp.json` or the token is missing.

## License

MIT.

## ผู้พัฒนา

พัฒนาและดูแลโดย [บริษัท ภัทรชัย อาร์ทิซาน จำกัด](https://phattarachai.dev) (Phattarachai Artisan)
บริษัทที่ปรึกษาและพัฒนาเว็บ ที่เรียนรู้และแบ่งปันกับชุมชน Laravel
แพ็กเกจนี้แบ่งปันให้ชุมชนนำไปใช้และต่อยอดได้อย่างอิสระ

ดูแพ็กเกจอื่นของเราได้ที่ [phattarachai.dev/open-source](https://phattarachai.dev/open-source)
และติดต่อเราได้ที่ [phattarachai.dev](https://phattarachai.dev/#contact)
