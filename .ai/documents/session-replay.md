# Session Replay — browser recording, standalone storage and the UI player

## Purpose

The browser SDK records a masked DOM replay. Relay mode forwards it through the relay route to the central Watchtower;
standalone mode stores it in the host app and plays it on its own replays pages. Dual mode never stores replays.

## Browser side

`resources/js/replay-config.js` parses the meta tag and builds the `replayIntegration()` options with the
Livewire/Inertia attributes masked. `replay-link.js` adds the `X-Watchtower-Replay-Id` header on same-origin
fetch/XHR and flushes the replay on a 5xx. `replay-integration.js` is the only one importing Sentry, and
`watchtower.js` dynamic-imports it so replay ships as its own chunk. Masking goes through the SDK's `maskAttributes`:
`beforeAddRecordingEvent` only sees custom events in SDK 11.x.

These files publish under the `watchtower-js` tag with the other browser helpers. Every one except
`replay-integration.js` is import-free, so `node --test` covers it without a bundler.

## Standalone storage

Segments are stored verbatim (zlib-compressed rrweb JSON) on `server.replay.disk` under `server.replay.path`, inside
the request. Replay bytes never go through the queue or Redis; the rate-limit counter is the only cache write.
Parsing (`ReplayEventMeta`, `ReplayRecording`) comes from core.

`ReplayIngest` decides each segment in this order, and the status code is how the server ends a recording, since the
SDK stops a replay on any non-2xx without retrying:

| Check | Answer |
| --- | --- |
| project's replay switch off, or `recordReplaysWhen()` returns off | 429, `replay` category limited for an hour |
| malformed, or a replay id that belongs to another project | 400 `invalid_replay` |
| `recordReplaysWhen()` says buffer, segment is a session one | 403 `replay_mode_refused` |
| replay rate bucket (`IngestCategory::Replay`) spent | 429, 60 s |
| over `max_segment_bytes`, `max_replay_bytes` or `max_segments` | 413 `replay_too_large` |
| the disk refused the write | 503 `replay_storage_unavailable` |

`Watchtower::replayModeOrNull()` gets a `ReplayContext` built from the project and the segment meta.
`StoreReplaySegment` holds the row lock on the replay while it checks the caps and writes.

`watchtower:prune` drops replays `retention_days` after their last segment: the objects on the disk first, then the
rows. A replay whose objects can't be deleted keeps its row so the next run retries it. `watchtower:doctor` reports the
disk, the projects with replays on and whether `post_max_size` fits a 5 MB segment.

## UI player

`resources/js/watchtower/replay/` mounts a vendored `@sentry/rrweb-player` UMD build from `resources/dist/rrweb-player/`,
served by `ReplayAssetController` behind the UI gate, so hosts install nothing. rrweb owns the inner stage `div`; React
must never render children into it.

- `ReplayPlayer.jsx` is the card: URL bar, stage, `Scrubber.jsx`, the controls, and `ReplayPanel.jsx` (breadcrumbs,
  network, console, errors, tags) when rendered with `panel`.
- `useReplayPlayer.js` loads the player and the segments, mounts rrweb, and owns the playback state and the resize
  handling.
- The plain modules (`clock`, `events`, `loader`, `markers`, `segments`, `stage`) are import-free and covered by
  `tests/js/replay-player.test.mjs`.

## Related APIs

- `GET {ui}/replays` → `UiController::replays`, `GET {ui}/replays/{replay}` → `UiController::replay`
- `GET {ui}/replays/{replay}/segments/{segment}` → `ReplayAssetController::segment`
- `GET {ui}/replay-player/{file}` → `ReplayAssetController::player`
- `php artisan watchtower:project replays-on|replays-off <project>`

## Related files

- [src/Server/Replays/](../../src/Server/Replays/): `ReplayIngest`, `StoreReplaySegment`, `ReplayStorage`, `RecordingSpan`, `ReplayErrors`
- [src/Replay/](../../src/Replay/): `ReplayMode`, `ReplayContext`
- [src/Server/Models/Replay.php](../../src/Server/Models/Replay.php), [ReplaySegment.php](../../src/Server/Models/ReplaySegment.php)
- [src/Server/Ui/](../../src/Server/Ui/): `ReplayListPresenter`, `ReplayDetailPresenter`, `ReplayPlayer`, `ReplaySummary`
- [src/Server/Http/Controllers/ReplayAssetController.php](../../src/Server/Http/Controllers/ReplayAssetController.php)
- [src/Console/PruneCommand.php](../../src/Console/PruneCommand.php), [src/Console/DoctorCommand.php](../../src/Console/DoctorCommand.php)
- [resources/js/watchtower/replay/](../../resources/js/watchtower/replay/), [ReplaysList.jsx](../../resources/js/watchtower/ReplaysList.jsx), [ReplayDetail.jsx](../../resources/js/watchtower/ReplayDetail.jsx)
- [config/watchtower.php](../../config/watchtower.php) (`replay`, `server.replay`)
- Tests: [tests/Server/ReplayIngestTest.php](../../tests/Server/ReplayIngestTest.php), [tests/Ui/ReplayPagesTest.php](../../tests/Ui/ReplayPagesTest.php), [tests/js/replay-player.test.mjs](../../tests/js/replay-player.test.mjs)
