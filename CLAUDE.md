# Watchtower Laravel — agent guide

## Scope

Sentry-compatible error tracking for Laravel. The public story is **standalone mode**: the host app owns the `watchtower_*` tables, the ingest endpoint, the issue UI and the MCP server. Relay and dual report to a central Watchtower server; that server's repo is private, so never link it from anything shipped (README, the Boost skill and guidelines, this file).

`inertiajs/inertia-laravel` is only suggested. Everything that touches it stays behind `UiPage::available()`, so a relay-only or headless Livewire/Filament host never needs it.

## Domain documentation

[`.ai/documents/index.md`](.ai/documents/index.md) maps the docs; read the relevant one before working in its domain.
rrweb owns the replay player's stage `div`: React must never render children into it.

## Core first

Ingest logic is shared with the central Watchtower server (`/Users/phatchai/www/watchtower`) through
[`phattarachai/watchtower-core`](https://github.com/phattarachai/watchtower-core) (sibling checkout at
`/Users/phatchai/www/packages/watchtower-core`). Before changing how an event is parsed, decoded, scrubbed,
normalized, trimmed or fingerprinted, make the change in core so the server gets it too. This package keeps only the
Laravel wiring: config → constructor arguments, queue/cache/DB, routes, the Sentry SDK hooks, and its own safeguards
(`SelfCaptureGuard`, `IngestThrottle`, queue backpressure, `watchtower:doctor`).

- Core is framework-free: no `illuminate/*`, no `config()`. Everything arrives through constructor arguments.
- Order: core PR → core release (a tag and a GitHub release, which pings Packagist) → bump `phattarachai/watchtower-core`
  here → then update the central server in the same way.
- If a fix can't wait for a core release, ship it here and open a follow-up to move it into core. Don't leave a
  permanent fork of core logic in this package.

## Tests

`composer test` runs both suites; the JS one is `node --test tests/js/*.test.mjs`, Node's built-in runner with no npm dependency.

## Canonical skill

The package ships the canonical Claude skill at `resources/boost/skills/watchtower-error-tracking/`. Keep `SKILL.md`,
`reference.md` and `connect.md` in step with the MCP entry `src/Console/InstallCommand.php` writes
([install.md](.ai/documents/install.md)). `new-issues.sh` (tested by `tests/js/new-issues.test.mjs`) and
`reference.md` § "Event payload shape" follow the central server's REST shapes.
