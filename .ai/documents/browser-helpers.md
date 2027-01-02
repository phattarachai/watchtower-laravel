# Browser helpers — Livewire and noise filtering before send

## Purpose

The JS helpers under `resources/js/` publish under the `watchtower-js` tag and wrap `Sentry.init(...)` (README §
"Browser errors"). Two of them shape events before they leave the browser; the replay ones are in
[session-replay.md](session-replay.md).

## Flow

`watchtower.js` runs `noise.js`, then the `beforeSend` hook in `livewire.js`:

- **`noise.js`** drops events whose user agent is a crawler and fingerprints every chunk-load failure as
  `['chunk-load-error']`. Core applies the same two rules at ingest (`BotDetector`, `Fingerprinter`), so its
  `BOT_USER_AGENT` must stay in step with core's. It takes the user agent as an argument.
- **`livewire.js`** drops Livewire's transient noise (419, a cancelled `wire:navigate`, a torn-down component, an
  all-null response) and restates a genuine failure as `LivewireRequestFailed: … HTTP <status>`, fingerprinted by
  status. Livewire rejects with a raw `{status, body, json, errors}` object, not an `Error`; without the restatement
  every server failure collapses into one `Object captured as exception with keys: …` issue whose stack is the minified
  SDK, so it reads as if Watchtower itself were crashing.

Every helper except `watchtower.js` and `replay-integration.js` is import-free, so `node --test` covers it without a
bundler or an npm install.

## Related files

- [resources/js/watchtower.js](../../resources/js/watchtower.js), [livewire.js](../../resources/js/livewire.js), [noise.js](../../resources/js/noise.js)
- Tests: [tests/js/](../../tests/js/)
