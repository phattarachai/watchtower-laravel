# Install — `watchtower:install` and the Claude MCP entry

## Purpose

`php artisan watchtower:install --dsn=…` wires a host app in one idempotent pass; `--dry-run` previews it. The user-facing
steps are in the README § "Install"; this doc keeps what an agent changing the installer needs.

## Flow

1. Validate the DSN: the last path segment must be numeric (stock Sentry SDKs reject anything else). A path prefix in
   front of it names a standalone host ([relay.md](relay.md)).
2. Write `WATCHTOWER_DSN` and `SENTRY_LARAVEL_DSN` to `.env`.
3. Patch `bootstrap/app.php` so `Integration::handles($exceptions)` runs inside `withExceptions(...)`.
4. Publish `config/watchtower.php`.
5. With a Vite config: set `VITE_SENTRY_DSN` (same value as `SENTRY_LARAVEL_DSN`), `VITE_SENTRY_TUNNEL=/api/watchtower-relay`
   and `VITE_SENTRY_ENVIRONMENT=${APP_ENV}`. Splitting backend and frontend into two projects is an edit of
   `VITE_SENTRY_DSN` afterwards (the skill's `reference.md` § "When to split into two projects").
6. Merge the Watchtower MCP server into the committed `.mcp.json` (below). `--no-mcp` skips it.

## The MCP entry

The installer writes `.mcp.json` itself, keeping other servers and replacing an older `watchtower` entry, because
`claude mcp add` can't set `headersHelper`. The entry shapes live in `Support\ClaudeMcpConfig`.

| DSN | URL | Auth |
| --- | --- | --- |
| central server | `/mcp/{project_id}` | the user's PAT through a `headersHelper`: Keychain (`claude-secret` / `WATCHTOWER_TOKEN`), then `$WATCHTOWER_TOKEN`, then `~/.watchtower/token` |
| standalone host (prefixed) | `{home}/mcp` | static `Bearer ${WATCHTOWER_MCP_TOKEN}`, minted on that host with `watchtower:project mcp-token` |
| embedded (this app) | `{app.url}/{server.path}/mcp` | static `Bearer ${WATCHTOWER_MCP_TOKEN}`, minted once by the install |

The relay entry uses a `headersHelper` because a static `${WATCHTOWER_TOKEN}` header goes out empty under cron and the
Claude desktop app, which never source `~/.zshrc`. The public DSN key is never an MCP credential: it ships to browsers.
A re-run keeps an existing embedded MCP token, since its plaintext is gone and replacing it would break every machine
holding it.

`watchtower:doctor`'s "Claude MCP" advisory checks the same entry outside production, and the Boost skill
(`connect.md`, `SKILL.md`, `reference.md` under `resources/boost/skills/watchtower-error-tracking/`) repeats it, so a
change to the entry changes all of them.

## Related files

- [src/Console/InstallCommand.php](../../src/Console/InstallCommand.php), [src/Support/ClaudeMcpConfig.php](../../src/Support/ClaudeMcpConfig.php), [src/Support/Dsn.php](../../src/Support/Dsn.php)
- [src/Support/EnvWriter.php](../../src/Support/EnvWriter.php), [BootstrapPatcher.php](../../src/Support/BootstrapPatcher.php), [FrontendPatcher.php](../../src/Support/FrontendPatcher.php)
- [src/Console/DoctorCommand.php](../../src/Console/DoctorCommand.php) (`claudeMcpAdvisory`)
- [resources/boost/skills/watchtower-error-tracking/](../../resources/boost/skills/watchtower-error-tracking/)
