# Relay — forwarding browser envelopes upstream

## Purpose

In relay and dual mode the browser SDK tunnels its envelopes to this app's relay route (`relay.path`, default
`/api/watchtower-relay`), and `RelayController` forwards them to the Watchtower named by `WATCHTOWER_DSN`. That
Watchtower is either the central server or another app's **standalone** install, so several apps can share one inbox.
Dual mode first stores the envelope in this app's own tables, then forwards it unless the local ingest answered 429.

## Which upstream

`Dsn::parse()` splits the DSN path into the numeric project id (last segment) and a `prefix`, everything before it:
empty for the central server, `watchtower` (the standalone `server.path`) for a standalone host. `Dsn::home()` is
scheme, host and prefix.

`Dsn::upstream()` then decides:

- **no prefix** → the central server's relay endpoint (`relay_url`), which reads the project from the envelope itself;
- **a prefix** → `{home}/api/{project}/envelope?sentry_version=7&sentry_key=…`, the standalone ingest endpoint. The
  envelope header's own DSN picks the project when it names the same home, because backend and browser may report to
  two projects there; any other envelope DSN goes to the configured project.

The relay answers 503 `watchtower_dsn_missing` when the DSN doesn't parse, and also when it points back at this app
(`isThisApp`): in dual mode an unset `WATCHTOWER_DSN` falls back to `SENTRY_LARAVEL_DSN`, this app's own standalone
project, and forwarding there would store every event twice. The check is mode `dual`, prefix equal to `server.path`,
and DSN host equal to `app.url`'s host.

Replay envelopes always forward synchronously and are not gzipped again; anything else goes through the queued
`ForwardEnvelope` job when `relay.async` is on (README § "Relay and dual mode").

## MCP for a standalone host

A prefixed DSN also changes the Claude MCP entry: `watchtower:install` writes the embedded entry
(`ClaudeMcpConfig::embeddedEntry`, `{home}/mcp`, `WATCHTOWER_MCP_TOKEN`) instead of the relay `headersHelper` entry,
and tells the user to mint the token on that host with `watchtower:project mcp-token {id}`. `watchtower:doctor`'s
"Claude MCP" advisory names that MCP URL and skips the `.mcp.json` checks. The install flow is in
[install.md](install.md).

## Related files

- [src/Http/Controllers/RelayController.php](../../src/Http/Controllers/RelayController.php), [src/Support/Dsn.php](../../src/Support/Dsn.php), [src/Support/EnvelopeForwarder.php](../../src/Support/EnvelopeForwarder.php), [src/Jobs/ForwardEnvelope.php](../../src/Jobs/ForwardEnvelope.php)
- [src/Console/InstallCommand.php](../../src/Console/InstallCommand.php) (`installMcp`), [src/Console/DoctorCommand.php](../../src/Console/DoctorCommand.php) (`claudeMcpAdvisory`)
- [config/watchtower.php](../../config/watchtower.php) (`dsn`, `mode`, `relay`)
- Tests: [tests/Unit/DsnTest.php](../../tests/Unit/DsnTest.php), [tests/Feature/RelayControllerTest.php](../../tests/Feature/RelayControllerTest.php), [tests/Server/RelayModeSwitchTest.php](../../tests/Server/RelayModeSwitchTest.php)
