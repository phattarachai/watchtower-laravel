# Connecting a repo to Watchtower (self-setup)

Run this when a repo should report to a central Watchtower (relay or dual mode) but Claude can't reach
it: no `watchtower*` entry in `.mcp.json`, no `mcp__watchtower*` tools, or `new-issues.sh` exits 2. It
finds the host and the project without asking, writes `.mcp.json`, and repairs a stale entry.
Standalone hosts skip it: the MCP is local (`{APP_URL}/{prefix}/mcp`, `${WATCHTOWER_MCP_TOKEN}`) and
`watchtower:install` already registered it.

An empty `WATCHTOWER_DSN` in local `.env` is often deliberate: the production DSN lives in the server's
env so local dev doesn't report into production. **Don't fill it in.** You need the host and the
project slug, not the DSN.

## 1. Token

`$WATCHTOWER_TOKEN`, else `~/.watchtower/token`. With neither, stop and tell the user the one-time
bootstrap. Never ask for the token in chat:

1. Mint a personal access token at `https://<watchtower-host>/me/access-tokens`.
2. Save it with `mkdir -p ~/.watchtower && (umask 077; cat > ~/.watchtower/token)` (paste, then
   Ctrl-D), so it stays out of shell history.
3. Add `export WATCHTOWER_TOKEN="$(cat ~/.watchtower/token)"` and
   `export WATCHTOWER_URL=https://<watchtower-host>` to the shell profile, then restart Claude Code.

Without a token you can still write `.mcp.json` (step 4) if the slug is already known.

## 2. Host — first hit wins

1. A `watchtower*` entry already in `.mcp.json`: the part before `/mcp/`.
2. `WATCHTOWER_DSN`, `SENTRY_LARAVEL_DSN` or `VITE_SENTRY_DSN` in `.env`: the part after `@`.
3. The same keys in `.env.example`.
4. `$WATCHTOWER_URL`.
5. The most common Watchtower host among sibling repos:
   `jq -r '.mcpServers[]?.url // empty' ../*/.mcp.json 2>/dev/null | grep -o '^https\?://[^/]*' | sort | uniq -c | sort -rn`.
6. Ask the user.

A DSN path with a prefix (`https://key@shop.test/watchtower/2`) belongs to an embedded Watchtower, not
a central one: stop here and use that host's own MCP.

## 3. Project

```bash
curl -fsS -H "Authorization: Bearer $WATCHTOWER_TOKEN" https://<watchtower-host>/api/v1/me/projects \
  | jq -r '.data[] | "\(.slug)\t\(.name)\t\(.team_slug)"'
```

Match, in order: the main repo's directory name (`basename "$(dirname "$(git rev-parse --path-format=absolute --git-common-dir)")"`,
so a worktree like `shop-rollout` still maps to `shop`); `APP_NAME` slugified; the DSN's numeric project
id, from step 2, against the id at the end of each project's `dsn`. Take the matching slug and every
`<slug>-<suffix>` sibling too (`shop` and `shop-demo`). If nothing matches, or the matches are
ambiguous, list the candidates and ask. A slug can differ from the repo name, so a guess is worse than asking.

## 4. Register

One entry per project: `watchtower` for the main slug, `watchtower-<suffix>` for each sibling. This is
the same command `watchtower:install` runs:

```bash
claude mcp add --transport http --scope project watchtower https://<watchtower-host>/mcp/<slug> \
  --header 'Authorization: Bearer ${WATCHTOWER_TOKEN}'
```

If an entry exists but points at the wrong host or slug, or carries a literal token or the DSN key,
run `claude mcp remove --scope project <name>` and add it again. The single quotes keep `${WATCHTOWER_TOKEN}`
literal. Never commit a token.

New MCP servers load only after Claude Code restarts. Until then, use REST through `new-issues.sh`,
which reads the same `.mcp.json`. Tell the user `.mcp.json` changed and should be committed; commit it
yourself only when the user has allowed commits (for example, "fix and ship" in a watch).

`php artisan watchtower:doctor` reports a missing or mismatched entry as an advisory.
