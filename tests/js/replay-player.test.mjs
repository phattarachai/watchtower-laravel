import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { gzipSync } from 'node:zlib';

import { clock, durationLabel } from '../../resources/js/watchtower/replay/clock.js';
import {
    errorEntries,
    firstViewport,
    indexAt,
    isPlayable,
    shortUrl,
    splitRecording,
    urlAt,
    urlTrack,
} from '../../resources/js/watchtower/replay/events.js';
import { bucketMarkers, markerTitle } from '../../resources/js/watchtower/replay/markers.js';
import { inflate, loadSegments, segmentNotices, sniffEncoding } from '../../resources/js/watchtower/replay/segments.js';
import { fitViewport, heightBudget } from '../../resources/js/watchtower/replay/stage.js';

/** The `replay_recording` body of a stock-SDK envelope fixture, as the server stores it. */
function recordingBody(name) {
    const bytes = readFileSync(new URL(`../Fixtures/replay/${name}.envelope`, import.meta.url));
    let offset = 0;
    const line = () => {
        const end = bytes.indexOf(0x0a, offset);
        const text = bytes.subarray(offset, end).toString();
        offset = end + 1;
        return text;
    };

    line(); // envelope header
    while (offset < bytes.length) {
        const header = JSON.parse(line());
        if (header.length === undefined) {
            line(); // a newline-terminated payload
            continue;
        }
        const payload = bytes.subarray(offset, offset + header.length);
        offset += header.length + 1;
        if (header.type === 'replay_recording') {
            return payload.subarray(payload.indexOf(0x0a) + 1);
        }
    }

    throw new Error(`no recording in ${name}`);
}

function fakeFetch(bodies) {
    return async (url) => {
        const body = bodies[url];
        if (body === undefined) {
            return new Response('gone', { status: 404 });
        }
        if (body === 500) {
            return new Response('boom', { status: 500 });
        }
        return new Response(body, { status: 200, headers: { 'X-Replay-Encoding': 'zlib' } });
    };
}

test('a stock-SDK segment is zlib and inflates to rrweb events with a full snapshot', async () => {
    const body = recordingBody('session-seg0');

    assert.equal(sniffEncoding(body), 'zlib');

    const events = JSON.parse(await inflate(body, 'zlib'));
    const { playable, frames } = splitRecording(events);

    assert.ok(Array.isArray(events) && events.length > 1);
    assert.ok(isPlayable(playable));
    assert.deepEqual(firstViewport(playable), {
        width: events.find((event) => event.type === 4).data.width,
        height: events.find((event) => event.type === 4).data.height,
    });
    assert.equal(frames.pages[0].url, 'http://localhost:8765/');
});

test('inflate sniffs an unknown encoding and passes plain JSON through', async () => {
    const json = '[{"type":4,"timestamp":1}]';

    assert.equal(await inflate(gzipSync(json), 'unknown'), json);
    assert.equal(await inflate(new TextEncoder().encode(json), 'none'), json);
    assert.equal(sniffEncoding(new TextEncoder().encode(json)), 'none');
});

test('loadSegments concatenates segments in order and sorts out missing from failed ones', async () => {
    const seg0 = recordingBody('session-seg0');
    const seg1 = recordingBody('session-seg1');
    const segments = [0, 1, 2, 3].map((id) => ({ id, url: `/s/${id}`, encoding: 'zlib' }));

    const result = await loadSegments(segments, { fetchImpl: fakeFetch({ '/s/0': seg0, '/s/1': seg1, '/s/3': 500 }) });

    const first = JSON.parse(await inflate(seg0, 'zlib'));
    assert.deepEqual(result.events.slice(0, first.length), first);
    assert.deepEqual(result.missing, [2]);
    assert.deepEqual(result.failed, [3]);
});

test('segmentNotices explains gaps and failures', () => {
    assert.deepEqual(segmentNotices([], [], []), []);
    assert.equal(segmentNotices([1], [], []).length, 2);
    assert.match(segmentNotices([], [], [4])[0], /Segment 4 failed/);
});

test('splitRecording keeps SDK frames out of the player and reads them for the panel', () => {
    const events = [
        { type: 4, data: { href: 'https://shop.example.com/', width: 1280, height: 720 }, timestamp: 1000 },
        { type: 2, data: {}, timestamp: 1001 },
        { type: 5, timestamp: 1500, data: { tag: 'breadcrumb', payload: { timestamp: 1.6, category: 'ui.click', message: 'button#buy' } } },
        { type: 5, timestamp: 1500, data: { tag: 'breadcrumb', payload: { timestamp: 1.7, category: 'ui.multiClick', message: 'button#buy' } } },
        { type: 5, timestamp: 1500, data: { tag: 'breadcrumb', payload: { timestamp: 1.8, category: 'console', level: 'warn', message: 'slow' } } },
        { type: 5, timestamp: 2000, data: { tag: 'performanceSpan', payload: { op: 'resource.fetch', description: 'https://shop.example.com/api/cart?token=x', startTimestamp: 2, endTimestamp: 2.25, data: { method: 'POST', statusCode: 500 } } } },
        { type: 5, timestamp: 3000, data: { tag: 'performanceSpan', payload: { op: 'navigation.push', description: 'https://shop.example.com/checkout', startTimestamp: 3 } } },
        { type: 3, data: {}, timestamp: 3100 },
    ];

    const { playable, frames } = splitRecording(events);

    assert.deepEqual(playable.map((event) => event.type), [4, 2, 3]);
    assert.deepEqual(frames.activity.map((entry) => entry.kind), ['click', 'problem']);
    assert.equal(frames.activity[0].timestamp, 1600);
    assert.deepEqual(frames.console.map((entry) => entry.level), ['warn']);
    assert.equal(frames.network[0].failed, true);
    assert.equal(frames.network[0].durationMs, 250);
    assert.equal(frames.navigation[0].url, 'https://shop.example.com/checkout');

    const track = urlTrack(frames);
    assert.equal(urlAt(track, 2500), 'https://shop.example.com/');
    assert.equal(urlAt(track, 3000), 'https://shop.example.com/checkout');
});

test('isPlayable needs a full snapshot and something after it', () => {
    assert.equal(isPlayable([{ type: 2, timestamp: 1 }]), false);
    assert.equal(isPlayable([{ type: 4, timestamp: 1 }, { type: 3, timestamp: 2 }]), false);
});

test('shortUrl drops a query string, which may carry a token', () => {
    assert.equal(shortUrl('https://shop.example.com/cart?token=abc'), '/cart?…');
    assert.equal(shortUrl('/plain'), '/plain');
});

test('errorEntries labels where an error came from', () => {
    const [php, browser] = errorEntries([
        { atMs: 10, title: 'QueryException', origin: 'php', url: '/i/1' },
        { atMs: 20, title: 'TypeError', origin: 'browser', url: '/i/2' },
    ]);

    assert.equal(php.label, 'PHP error');
    assert.equal(browser.label, 'Browser error');
    assert.equal(browser.kind, 'error');
});

test('bucketMarkers collapses neighbours and the most severe kind wins', () => {
    const markers = bucketMarkers(
        [
            { kind: 'click', timestamp: 1000, label: 'Click', detail: 'a' },
            { kind: 'error', timestamp: 1001, label: 'Browser error', detail: 'b' },
            { kind: 'navigation', timestamp: 9000, label: 'Navigation', detail: '/x' },
            { kind: 'console', timestamp: 5000, label: 'log', detail: 'ignored' },
        ],
        1000,
        10_000,
    );

    assert.deepEqual(markers.map((marker) => [marker.kind, marker.entries.length]), [['error', 2], ['navigation', 1]]);
    assert.match(markerTitle(markers[0]), /^0:00\nClick: a\nBrowser error: b$/);
});

test('fitViewport contains a normal viewport and scrolls a very tall one', () => {
    const contained = fitViewport(1000, 600, { width: 1280, height: 720 });
    assert.equal(contained.scrolls, false);
    assert.ok(contained.width <= 1000 && contained.height <= 600);

    const tall = fitViewport(1000, 600, { width: 1280, height: 2653 });
    assert.equal(tall.scrolls, true);
    assert.equal(tall.width, 1000);
    assert.equal(tall.stageHeight, 600);

    assert.equal(heightBudget({ windowHeight: 400 }), 360);
    assert.equal(heightBudget({ windowHeight: 2000 }), 760);
    assert.equal(heightBudget({ windowHeight: 400, fullscreenHeight: 1200 }), 1200);
});

test('indexAt finds the row at the playhead', () => {
    assert.equal(indexAt([0, 100, 200], -1), -1);
    assert.equal(indexAt([0, 100, 200], 150), 1);
    assert.equal(indexAt([0, 100, 200], 999), 2);
});

test('clock formats offsets and durations', () => {
    assert.equal(clock(65_000), '1:05');
    assert.equal(clock(3_725_000), '1:02:05');
    assert.equal(durationLabel(null), '—');
    assert.equal(durationLabel(7), '0:07');
});
