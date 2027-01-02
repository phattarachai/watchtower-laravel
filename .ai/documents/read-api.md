# Read API — read-only fix candidates for tools

## Purpose

A tool that collects errors (a nightly fixer) gets the unresolved errors of one or more standalone projects without
holding an MCP token, which can also resolve and ignore issues and reads whole events. The endpoint answers in the same
shape as the central server's fix-candidates endpoint, so one tool reads both. Off unless
`WATCHTOWER_READ_API_ENABLED=true`; the route is not even registered otherwise.

## Tokens

`ReadToken` is a credential for this endpoint only. It names the project ids it may read, always expires (the command
caps it at 365 days, default 90), and is stored as a sha256 hash with a `wt_read_` plaintext shown once at `mint()`.
`findValid()` matches the hash and skips expired rows. `recordUse()` writes `last_used_at`/`last_used_ip` at most once
a minute per IP, so a polling tool doesn't turn every read into a write.

`ReadTokenAuth` accepts the token in the `Authorization: Bearer` header only, because a query string ends up in access
logs. DSN keys and MCP tokens are never accepted here, and a read token never opens the MCP server. It stores the token
on the request attribute `watchtower_read_token` and marks the response `Cache-Control: no-store, private`.

## Flow

```
GET {server.path}/api/v1/fix-candidates?since_hours=N
  → server.read_api.middleware (throttle:30,1) → ReadTokenAuth
  → FixCandidateController: since_hours clamped to 1..168, default 24
  → FixCandidates::since() → payload() per issue → {"data": [...]}
```

`FixCandidates::since()` picks, among the token's projects that are active, the unresolved `error`/`fatal` issues last
seen in the window that have a *deployed* event in it (an environment that is set, not `local`, not `*.local`), loudest
(`event_count`) first, at most 100.

## Payload

An allowlist, never the stored event: id, masked title, level, counts, first/last seen, last status change, the
latest deployed event's environment and `server_name`, the UI permalink, the project slug, and a masked
`ClaudeIssuePrompt` with the stack trace. No user, cookie, header, request body, query string or breadcrumb leaves.

Masking runs on the title and the prompt, because an exception message can quote what a customer typed: URLs lose
their query string, emails become `[email]`, and Thai national ids, phone numbers and digit runs of nine or more become
`[number]`. An event can be sent by anyone holding a browser DSN, so consumers must treat titles and messages as
untrusted text (README § "Read API").

`watchtower:doctor` reports the API when it is on: a missing token table, no valid token, or the last one expiring
within 14 days is a warning.

## Related APIs

- `GET {server.path}/api/v1/fix-candidates` → `FixCandidateController`, route `watchtower.server.fix-candidates`
- `php artisan watchtower:read-token {list|create|revoke}` (`--project=` repeatable, `--days=`)

## Related files

- [src/Server/Http/Controllers/FixCandidateController.php](../../src/Server/Http/Controllers/FixCandidateController.php), [src/Server/Http/Middleware/ReadTokenAuth.php](../../src/Server/Http/Middleware/ReadTokenAuth.php)
- [src/Server/Support/FixCandidates.php](../../src/Server/Support/FixCandidates.php), [ClaudeIssuePrompt.php](../../src/Server/Support/ClaudeIssuePrompt.php)
- [src/Server/Models/ReadToken.php](../../src/Server/Models/ReadToken.php), [database/migrations/2026_12_31_000001_create_watchtower_read_tokens_table.php](../../database/migrations/2026_12_31_000001_create_watchtower_read_tokens_table.php)
- [src/Console/ReadTokenCommand.php](../../src/Console/ReadTokenCommand.php), [src/Console/DoctorCommand.php](../../src/Console/DoctorCommand.php) (`readApiAdvisory`)
- [routes/server.php](../../routes/server.php), [config/watchtower.php](../../config/watchtower.php) (`server.read_api`)
- Tests: [tests/Server/ReadApiTest.php](../../tests/Server/ReadApiTest.php)
