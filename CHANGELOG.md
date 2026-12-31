# Changelog

All notable changes to `phattarachai/watchtower-laravel` are documented here.

Release notes are drafted automatically from merged pull requests and published on the
[Releases page](https://github.com/phattarachai/watchtower-laravel/releases) — that page is the authoritative log.

This file records anything released before that automation landed.

## Upgrade notes

### 1.13.0

- **A relay app can report to a standalone host.** With `WATCHTOWER_DSN=https://{key}@{host}/watchtower/{id}` the
  browser relay now posts to that project's ingest endpoint. Before, it refused a DSN with a path prefix and answered
  503, so only backend errors arrived. One standalone Watchtower can now collect several apps: create a project for each
  with `watchtower:project create`, and set the other apps to `WATCHTOWER_MODE=relay` with the DSN it prints.
- **A read-only API for tools** at `GET /{prefix}/api/v1/fix-candidates`, off by default. It has its own expiring tokens
  (`watchtower:read-token`), which can't change an issue or open the MCP server. Run `php artisan migrate` (adds
  `watchtower_read_tokens`), then set `WATCHTOWER_READ_API_ENABLED=true`. See the README's "Read API".

### 1.12.0

- **The relay MCP entry now resolves its token through a `headersHelper`.** `watchtower:install` writes `.mcp.json`
  itself (`claude mcp add` can't set `headersHelper`), so it no longer needs the `claude` CLI on PATH. It keeps every
  other server and replaces an existing `watchtower` entry. The helper reads the macOS Keychain (service
  `claude-secret`, account `WATCHTOWER_TOKEN`), then `$WATCHTOWER_TOKEN`, then `~/.watchtower/token`. The old static
  `Authorization: Bearer ${WATCHTOWER_TOKEN}` header went out empty under cron, scheduled `claude -p` runs and the
  Claude desktop app, which never source `~/.zshrc`, so the MCP answered 401 there.
- To upgrade an existing repo, re-run `php artisan watchtower:install` (or paste the entry from the skill's
  `connect.md`), and store your PAT in the Keychain or `~/.watchtower/token` rather than only exporting it.
- `watchtower:doctor` passes the helper entry, warns on the static header, and also finds a token in the Keychain.
- Standalone and dual installs keep a static `Bearer ${WATCHTOWER_MCP_TOKEN}` header: that token is per project.

### 1.11.0

- **Session Replay in `standalone` mode.** Run `php artisan migrate`: it adds `watchtower_replays`,
  `watchtower_replay_segments`, `watchtower_projects.replays_enabled` and `watchtower_events.replay_id`.
- Point `WATCHTOWER_REPLAY_DISK` at a private disk (default `local`) and, if you like, `WATCHTOWER_REPLAY_PATH`
  (default `watchtower/replays`). Segments are stored verbatim there; nothing replay-shaped enters the queue or Redis.
  `watchtower:prune` deletes each object with its row after `WATCHTOWER_REPLAY_RETENTION_DAYS` (30).
- Turn a project on in Settings → Projects or with `php artisan watchtower:project replays-on <project>`, then set
  the two sample rates as in relay mode. Allow 5 MB bodies (nginx `client_max_body_size`, PHP `post_max_size`).
- `Watchtower::recordReplaysWhen()` may now answer a `ReplayMode` (`Buffer`, `Session`, `Off`) or its string value,
  and receives a `?ReplayContext` second argument when the embedded server decides on a segment. A plain `bool`
  callback works as before.
- The issue page plays the linked replay; a new **Replays** page lists them. The player is a vendored
  `@sentry/rrweb-player` build the package serves itself, so there is nothing to install on the host.
- Requires `phattarachai/watchtower-core` ^1.4. `relay` is unchanged; `dual` still refuses replay envelopes
  (now with the error code `replay_not_supported`).

### 1.9.0

- **Session Replay, relay mode only, off by default.** Set `WATCHTOWER_REPLAY_ON_ERROR_SAMPLE_RATE` (or
  `WATCHTOWER_REPLAY_SESSION_SAMPLE_RATE`) above 0 and turn on the project's replay switch on the central Watchtower.
  `@watchtowerUser` then renders `<meta name="watchtower-replay">`, and `initWatchtower()` lazy-loads the SDK's
  `replayIntegration()` with every masking default on, plus Livewire's `wire:snapshot` / `wire:effects` and Inertia's
  `data-page` attributes masked. With both rates at 0 the page loads no replay code.
- **Re-publish the browser helper**: `php artisan vendor:publish --tag=watchtower-js --force`. It adds
  `replay-config.js`, `replay-integration.js` and `replay-link.js` next to `watchtower.js`. Run `php artisan view:clear`
  once so cached layouts pick up the new `@watchtowerUser` output.
- **PHP errors link to the replay.** Same-origin fetch and XHR requests carry `X-Watchtower-Replay-Id` while a replay
  runs, `WatchtowerUserContext` sets it as the `replayId` tag, and a 5xx response flushes an on-error replay. The
  middleware is now registered when replay is on even with `WATCHTOWER_USER_CONTEXT=false` (it then only tags the replay).
- `Watchtower::recordReplaysWhen(fn (Request $request): bool => …)` vetoes routes or users.
- **Relay:** replay envelopes are forwarded inline and byte for byte, even with `WATCHTOWER_RELAY_ASYNC=true`. Host nginx
  `client_max_body_size` and PHP `post_max_size` must allow 5 MB.
- **Standalone / dual:** replay never starts, and the embedded server answers replay envelopes
  `429` + `X-Sentry-Rate-Limits: 3600:replay:project` instead of a silent 200; `dual` no longer forwards them upstream. Its per-minute 429 now names the
  `error` category (`60:error:project`) rather than `event`, which the browser SDK never checked.
- `watchtower:doctor` reports the replay setting (and warns about a stale published helper, a low `post_max_size`, or
  a rate set outside relay mode); `watchtower:test` prints it; `watchtower:install` writes both rate keys switched off.

### 1.8.0

- **URLs are scrubbed at the SDK.** A query value whose key is in `before_send.scrub_keys`, and a signed URL's
  `signature`, become `[Filtered]` in `request.url` and `request.query_string`. A token in the URL path needs a regex
  in the new `before_send.scrub_url_patterns` (empty by default; an older published config gets the empty list).
- **Sampled transactions are scrubbed too.** The package now chains `before_send_transaction` the way it chains
  `before_send`, ahead of any callback in `config/sentry.php`. An app-level callback that only redacted a URL token
  can move into `scrub_url_patterns`.

### 1.7.0

- **The MCP server stops treating the public DSN key as a read credential.** That key ships to every browser in
  `VITE_SENTRY_DSN`, so anyone who opened the site could read its events and resolve its issues.
- **Relay installs:** `watchtower:install` now registers `{host}/mcp/{project_id}` with
  `Authorization: Bearer ${WATCHTOWER_TOKEN}`, your personal access token on the central server, read from Claude
  Code's environment. Re-run `watchtower:install --no-interaction` or edit `.mcp.json` by hand, and export
  `WATCHTOWER_TOKEN`. The REST examples in the skill moved to `/api/v1/projects/{project}/…`.
- **Standalone / dual installs:** run `php artisan migrate` (adds `watchtower_projects.mcp_token_hash`), then
  `php artisan watchtower:project mcp-token <project>`, export the token as `WATCHTOWER_MCP_TOKEN`, point `.mcp.json`
  at `Bearer ${WATCHTOWER_MCP_TOKEN}`, and set `WATCHTOWER_MCP_LEGACY_KEYS=false`. Until you do, the public key still
  works and logs a deprecation; the default flips in 2.0.
- Re-publish the skill with `php artisan boost:update` so Claude stops committing keys into `.mcp.json`.

### 1.6.0

- Requires `phattarachai/watchtower-core` ^1.3.
- **Crawler browser events are dropped.** The browser helper drops events whose `navigator.userAgent` is a crawler
  (Googlebot, GoogleOther, bingbot, AdsBot, …), and standalone/dual ingest drops them server-side too
  (`WATCHTOWER_DROP_BOT_EVENTS`, default `true`). Server-side events and HeadlessChrome browser tests still report.
- **Chunk-load failures share one issue.** `Failed to fetch dynamically imported module: …/Show-<hash>.js` and the
  Safari, Firefox and Vite CSS equivalents now group as `chunk-load-error` instead of one issue per hash. Resolve the
  old per-hash issues; they stop receiving events.
- **Re-publish the browser helper** to pick up the SDK-side rules: `php artisan vendor:publish --tag=watchtower-js --force`.
  It now writes a third file, `resources/js/vendor/noise.js`. Ingest covers old clients in the meantime.

### 1.5.2

- **`watchtower:doctor` reads the Horizon plan the way Horizon runs it.** A supervisor for the Watchtower queue defined
  only under `horizon.defaults` runs in every environment, because Horizon merges `defaults` into each one. The doctor
  only counted supervisors also listed under the environment, so it failed "Horizon listens on [watchtower]" while the
  supervisor was running. It now merges `defaults` into the first environment key that matches `APP_ENV`, `*` and other
  patterns included, and skips a supervisor scaled to `maxProcesses` 0. When no environment key matches, Horizon starts
  nothing, so the check still fails.

### 1.5.1

- **`WATCHTOWER_UI_THEME` works with a config published by 1.4 or earlier.** Laravel's `mergeConfigFrom` only fills
  missing top-level keys, so a published `server` block hid `server.ui.theme` and the setting did nothing until the
  config was re-published. The package now fills missing keys at any depth from its defaults, including under
  `config:cache`. Lists you published (scrub keys, ignored exceptions, middleware) are kept as written, not merged.
  The 1.5 scrubbing changes already applied to an old config, and still do.
- **Re-publishing the page respects a TypeScript app.** `vendor:publish --tag=watchtower-inertia --force` now writes
  `resources/js/pages/Watchtower.tsx` when the app is TypeScript (`tsconfig.json`, `resources/js/app.tsx` or an
  existing `Watchtower.tsx`), the same detection `watchtower:install` uses. On 1.5.0 it wrote `Watchtower.jsx` beside
  the `.tsx`, and the app kept loading the old `.tsx`. If you re-published on 1.5.0 in a TypeScript app, delete
  `resources/js/pages/Watchtower.jsx` and run the publish command again. `watchtower:doctor` now warns when both files
  exist.

### 1.5.0

- Requires `phattarachai/watchtower-core` ^1.2. **Issue titles read better, and grouping doesn't change.** A bare date shows
  as `<DATE>` (it was `<N>-10-04`), and a pure decimal such as a memory size shows as `<N>` (it was `<HASH>`). The fingerprint
  keeps its old rules, so no stored issue regroups. Existing issues pick up the new title on their next event.
- **Scrubbing.** `X-XSRF-TOKEN` (which Inertia and axios send on every request), `X-CSRF-TOKEN` and a form's `_token` are now
  always scrubbed, by the SDK filter and by ingest alike, even when your published `config/watchtower.php` predates them.
  The Sentry SDK filters only `Authorization` and `Cookie`. With `SENTRY_SEND_DEFAULT_PII=true`, every cookie value is now
  `[Filtered]` (the names are kept), the session and remember-me cookies included.
- **Chained exceptions.** The Stacktrace tab, the alert email, the MCP `list_events` tool and the Copy Markdown prompt now
  show the exception that was thrown (the one the title names), not its innermost cause. The causes are listed below it
  as "Caused by" sections. Sentry orders `exception.values` oldest first.
- **Settings.** The key is masked in the DSN and every install snippet as well as the key row; **Reveal key** shows it,
  and Copy always copies the real value. The Laravel snippet now says `SENTRY_SEND_DEFAULT_PII=false`, matching the
  installer default.
- New `WATCHTOWER_UI_THEME` (`auto` | `light` | `dark`, default `auto`). `auto` keeps the current behaviour: dark under the
  host's `.dark` class.
- `watchtower:install` finds the Inertia root view (a top-level `resources/views/*.blade.php` rendering `@inertia`, such
  as the React starter kit's `app.blade.php`) when placing `@watchtowerUser`.
- The published page stub no longer reads `document` during SSR. If you published `resources/js/pages/Watchtower.jsx` (or `.tsx`)
  earlier and run Inertia SSR, re-publish it (`php artisan vendor:publish --tag=watchtower-inertia --force`) or guard the
  `document.querySelector` line with `typeof document === 'undefined'`.

### 1.4.0

- `inertiajs/inertia-laravel` moved from `require` to `suggest`, so relay-only and headless Livewire, Filament or Blade
  apps no longer install it. Nothing that worked stops working, but if your app uses the standalone issue UI and never
  required Inertia itself (it only came in through this package), run `composer require inertiajs/inertia-laravel`
  before your next `composer update`. Without it the UI routes aren't registered, and `watchtower:doctor` says so.
- `watchtower:install --standalone` without Inertia skips the page stub, Vite alias and `watchtower.css`, and says how
  to add the UI later.
- `watchtower:doctor` treats `WATCHTOWER_UI_ENABLED=false` as a headless install (advisory, not a failure) and skips
  the page, alias and Tailwind checks for it.

### 1.3.0

- Requires `phattarachai/watchtower-core` ^1.1 — the event pipeline (scrub → normalize → trim) and the gzip inflate cap now
  come from core, shared with the central server.
- New defaults, opt-out via env: `WATCHTOWER_MAX_QUEUE_DEPTH=5000` (past it, events are counted rather than queued; `0`
  disables) and `WATCHTOWER_REDACT_SQL_VALUES=true` (SQL error messages lose their inlined row values; breadcrumb
  `bindings` are dropped). Breadcrumb `data` is now key-scrubbed like request data.
- Alert mail (`IssueAlertMail`) is queued on `WATCHTOWER_QUEUE_CONNECTION` / `WATCHTOWER_QUEUE_NAME` instead of the
  app's default queue, so the Watchtower supervisor must be running for alerts to go out.
- `watchtower:doctor` warns when the queue's Redis has no `maxmemory` or an evicting policy.

### 1.2.0

- **Move `ProcessEventJob` to a dedicated queue** on Redis/Horizon hosts: add a Horizon supervisor for `watchtower`, deploy,
  then set `WATCHTOWER_QUEUE_NAME=watchtower`. `watchtower:doctor` now fails when no supervisor consumes the configured
  queue. The default is unchanged (the host's default queue), so upgrading strands nothing.
- Cap Redis with `maxmemory` + `maxmemory-policy noeviction`.
- Behaviour changes, all opt-out via env: every ingest path is rate-limited per project and per fingerprint
  (`WATCHTOWER_RATE_LIMIT_PER_FINGERPRINT_PER_MIN`, default 20 — over-budget events are counted on their group, not
  stored); events are trimmed to `WATCHTOWER_MAX_EVENT_BYTES` (200 KB) before queueing; relay forwards are gzipped
  (`WATCHTOWER_FORWARD_GZIP`); Watchtower's own queue failures are never self-captured.
