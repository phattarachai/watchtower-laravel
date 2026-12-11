# Connecting a repo to Watchtower (self-setup)

Run this when a repo should report to a central Watchtower (relay or dual mode) but Claude can't reach
it: no `watchtower*` entry in `.mcp.json`, no `mcp__watchtower*` tools, or `new-issues.sh` exits 2. It
finds the host and the project without asking, writes `.mcp.json`, and repairs a stale entry.
Standalone hosts skip it: the MCP is local (`{APP_URL}/{prefix}/mcp`, `${WATCHTOWER_MCP_TOKEN}`) and
`watchtower:install` already wrote it.

An empty `WATCHTOWER_DSN` in local `.env` is often deliberate: the production DSN lives in the server's
env so local dev doesn't report into production. **Don't fill it in.** You need the host and the
project slug, not the DSN.

## 1. Token

The `.mcp.json` entry's `headersHelper` looks in three places, first hit wins: the macOS Keychain
(service `claude-secret`, account `WATCHTOWER_TOKEN`), `$WATCHTOWER_TOKEN`, then `~/.watchtower/token`.
Don't rely on `$WATCHTOWER_TOKEN` alone: cron jobs and the Claude desktop app never source `~/.zshrc`,
so an exported variable is missing there. With none of the three, stop and tell the user the one-time
bootstrap. Never ask for the token in chat:

1. Mint a personal access token at `https://<watchtower-host>/me/access-tokens`.
2. Store it where every process can read it, so it stays out of shell history:
   - macOS: `security add-generic-password -U -s claude-secret -a WATCHTOWER_TOKEN -w` (it prompts for the token).
   - Linux and servers: `mkdir -p ~/.watchtower && (umask 077; cat > ~/.watchtower/token)` (paste, then Ctrl-D).
3. Optionally add `export WATCHTOWER_URL=https://<watchtower-host>` to the shell profile, so the skill
   finds the host when `.env` has no DSN. Restart Claude Code.

For the REST calls below, read the token the same way:
`TOKEN=$(security find-generic-password -s claude-secret -a WATCHTOWER_TOKEN -w 2>/dev/null || echo "${WATCHTOWER_TOKEN:-$(cat ~/.watchtower/token 2>/dev/null)}")`.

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
curl -fsS -H "Authorization: Bearer $TOKEN" https://<watchtower-host>/api/v1/me/projects \
  | jq -r '.data[] | "\(.slug)\t\(.name)\t\(.team_slug)"'
```

Match, in order: the main repo's directory name (`basename "$(dirname "$(git rev-parse --path-format=absolute --git-common-dir)")"`,
so a worktree like `shop-rollout` still maps to `shop`); `APP_NAME` slugified; the DSN's numeric project
id, from step 2, against the id at the end of each project's `dsn`. Take the matching slug and every
`<slug>-<suffix>` sibling too (`shop` and `shop-demo`). If nothing matches, or the matches are
ambiguous, list the candidates and ask. A slug can differ from the repo name, so a guess is worse than asking.

## 4. Register

One entry per project: `watchtower` for the main slug, `watchtower-<suffix>` for each sibling. Write
it into `.mcp.json` under `mcpServers`, keeping every other server; this is the entry
`watchtower:install` writes (`claude mcp add` can't set `headersHelper`, so edit the file):

```json
"watchtower": {
    "type": "http",
    "url": "https://<watchtower-host>/mcp/<slug>",
    "headersHelper": "sh -c 't=$(security find-generic-password -s claude-secret -a WATCHTOWER_TOKEN -w 2>/dev/null); [ -n \"$t\" ] || t=$WATCHTOWER_TOKEN; [ -n \"$t\" ] || t=$(cat \"$HOME/.watchtower/token\" 2>/dev/null); printf \"{\\\"Authorization\\\":\\\"Bearer %s\\\"}\" \"$t\"'"
}
```

Claude Code runs the helper at connect time, so the committed file holds no token. If an entry exists
but points at the wrong host or slug, carries a literal token or the DSN key, or sends a static
`"headers": {"Authorization": "Bearer ${WATCHTOWER_TOKEN}"}` (it goes out empty under cron and the
desktop app), replace it with the entry above. Never commit a token.

New MCP servers load only after Claude Code restarts. Until then, use REST through `new-issues.sh`,
which reads the same `.mcp.json`. Tell the user `.mcp.json` changed and should be committed; commit it
yourself only when the user has allowed commits (for example, "fix and ship" in a watch).

`php artisan watchtower:doctor` reports a missing or mismatched entry as an advisory.
