# Watching production after a deploy

The flow for "/watchtower-error-tracking watch [2h]", "monitor watchtower" or "เฝ้า error หลัง deploy":
a self-paced `/loop` that looks only at issues that are new or seen again since the watch began,
pushes real bugs to the user's phone, fixes them if allowed, and stops at the end of the window with
a short summary.

- [1. Start (first tick only)](#1-start-first-tick-only)
- [2. Each tick](#2-each-tick)
- [3. Notify](#3-notify)
- [4. Already fixed?](#4-already-fixed)
- [5. Fix, only if allowed](#5-fix-only-if-allowed)
- [6. Pacing](#6-pacing)
- [7. Stop and summarise](#7-stop-and-summarise)

`new-issues.sh` (next to this file, run as `bash <skill-dir>/new-issues.sh`) does the polling over REST
and keeps the watch's state outside the repo, in `~/.local/state/watchtower/<repo>.json`. That way a tick
doesn't depend on the conversation surviving compaction, and doesn't need an MCP server that was added
mid-session. `--help` lists every flag. Its exit code tells the tick what happened: `0` nothing new,
`10` issues printed, `3` window over, `2` setup missing.

## 1. Start (first tick only)

1. **Setup.** Run `new-issues.sh --status`. If there's no state yet, check that `.mcp.json` has a
   `watchtower*` entry and that a token exists. If either is missing, follow [`connect.md`](connect.md)
   first.
2. **Window.** Take it from the request (`watch 2h`, `watch 45m`). The default is `2h`.
3. **Ask once** with a single question:
   - *Watch only*: report, never edit.
   - *Fix locally*: failing test and fix, no commit or push.
   - *Fix and ship*: through the host's own ship flow.

   Don't ask again during the watch.
4. **Last deploy time.** Use the first of these that exists: the host's ship notes (`.ai/ship.md`), the
   latest successful deploy run (`gh run list --branch <default> --status success --limit 5`), or the
   time of the last commit on the default branch's upstream.
5. Run `new-issues.sh --init --window <w> --may-fix watch|local|ship --deployed-at <ISO>`. This records
   every open issue and its `last_seen_at` as the baseline.
6. Hand off to `/loop` with no interval (dynamic pacing) and the same prompt, e.g.
   `/loop /watchtower-error-tracking watch 2h`. Later ticks see that the state exists and skip this step.

## 2. Each tick

Run `new-issues.sh`. It prints one block per issue whose id is new (`NEW`) or whose `last_seen_at`
moved (`AGAIN`):

```
[shop] #2493 NEW  users=1 events=2 level=error  first=11-30 12:24 last=11-30 12:24
  event 9bb418ac php.laravel release=a1b2c3d at=11-30 12:24  BEFORE LAST DEPLOY
  POST https://shop.example/livewire/update
  TypeError: Unsupported operand types: null - HtmlString
  at app/Filament/OrderForm.php:389 in OrderResource::{closure}()  <-  app/Http/Middleware/Locale.php:22 in Locale::handle()
  caused by …            (only when the exception has a previous one)
  https://<watchtower-host>/projects/shop/issues/2493
```

Sort each issue into a bucket from [`sweep.md` § 3](sweep.md#3-classify). The frames line shows the two
innermost in-app frames, because the outer one is often middleware. When the block isn't enough, read
the full event with `get_event` or `curl …/events/<id>` and `jq`.

## 3. Notify

When an issue is a **real bug with users > 0**, push it to the user right away. Don't wait for the
summary. Use whatever the session has: a push-notification tool (`PushNotification`) or a notification
skill the user installed (Telegram, Slack, …). With neither, write it at the top of the tick's
output. Send one line: project, issue id, users, exception, URL. Then run `new-issues.sh --notified <id>`
so later ticks show `(notified)` and you don't push the same issue twice. Don't push probe bots, link
scanners or issues with 0 users.

## 4. Already fixed?

Many issues are already fixed. In one live watch, 5 of 12 were. Before fixing anything, check:

- **`BEFORE LAST DEPLOY`**, or a `release` older than the deployed commit: the event came from the old
  code. Open the failing in-app frame at `HEAD` and run `git log -L<line>,<line>:<file>` or `git log <release>..HEAD -- <file>`.
  If the line changed, the issue is a candidate to resolve once it stays quiet. Don't fix it again.
- **A browser event after the deploy** can still come from a stale tab running the old bundle. Compare
  its `release` and the bundle file name in the frames with the current build.
- **`AGAIN` on an issue you fixed in this watch**, with an event after the fix's deploy: the fix didn't
  hold. Look again.

## 5. Fix, only if allowed

- *Watch only*: add the issue to the summary list with its evidence block.
- *Fix locally* or *Fix and ship*: write a failing test that reproduces the event (its request, input
  and frames), then fix it. Run the host's own checks: `CLAUDE.md`, `.ai/ship.md`, the project's test
  skill. Don't guess a test command.
- *Fix and ship* only: land the fix through the host's ship flow (`.ai/ship.md`, or a ship skill such as
  `just-ship`). After the deploy, run `new-issues.sh --deployed-at <ISO>`, so `BEFORE LAST DEPLOY` and the
  pacing reset to the new deploy.

Fix one issue at a time. A fix that needs a product decision (a refund, a data repair, a behaviour change)
goes on the summary list. Don't decide it yourself.

## 6. Pacing

Choose each `ScheduleWakeup` delay from the tick's footer (`quiet ticks: N`, `window: …`):

| Situation | Delay |
|---|---|
| First hour after a deploy, or any issue this tick | 10–15 min (600–900 s) |
| Two or more quiet ticks in a row | 25–30 min (1500–1800 s) |
| Less time left than the delay | the time left, so the last tick lands at the window's end |

## 7. Stop and summarise

When `new-issues.sh` exits `3`, or the footer says `window: over`, finish that tick's issues, then call
`ScheduleWakeup` with `stop: true` and give the summary:

- issues seen, grouped by bucket (id, title, users, one line of evidence)
- what was fixed: commits, and whether each one is deployed
- what was pushed to the phone
- a **proposed** triage list: resolve (fixed and deployed, or already fixed at `HEAD`), snooze, ignore

**Never resolve, ignore or snooze an issue during the watch unless the user asks.** Change statuses only
after the user approves the list, and resolve a fixed issue only once the fix is deployed.
