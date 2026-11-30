import { test, before, after } from 'node:test';
import assert from 'node:assert/strict';
import { createServer } from 'node:http';
import { execFile } from 'node:child_process';
import { mkdtempSync, readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const SCRIPT = join(dirname(fileURLToPath(import.meta.url)), '../../resources/boost/skills/watchtower-error-tracking/new-issues.sh');
const TOKEN = 'wt_pat_test';

/** Issues the stub serves; tests move last_seen_at and add ids between ticks. */
const issues = new Map();
const requests = [];

const issue = (id, lastSeen, extra = {}) => ({
    id,
    title: `Issue ${id}`,
    level: 'error',
    status: 'unresolved',
    user_count: 2,
    event_count: 5,
    first_seen_at: '2026-11-30T08:00:00.000000Z',
    last_seen_at: lastSeen,
    permalink: `https://watchtower.example/issues/${id}`,
    ...extra,
});

/** The shape EventDetailResource returns: flat stacktrace (innermost last) and causes. */
const eventDetail = (id) => ({
    data: {
        id: `00000000-0000-4000-8000-00000000000${id}`,
        group_id: id,
        received_at: '2026-11-30T09:30:00.000000Z',
        release: 'abc1234def567890',
        environment: 'production',
        sdk_name: 'sentry.php.laravel',
        request: { method: 'POST', url: `https://shop.example/orders/${id}` },
        exception: { type: 'Illuminate\\Database\\QueryException', value: 'SQLSTATE[23000]:\n  duplicate key', top_frame: {} },
        stacktrace: [
            { filename: 'app/Http/Middleware/Locale.php', lineno: 12, function: 'handle', in_app: true },
            { filename: 'app/Http/Controllers/OrderController.php', lineno: 88, function: 'store', in_app: true },
            { filename: 'app/Models/Order.php', lineno: 42, function: 'total', in_app: true },
            { filename: 'vendor/laravel/framework/src/Database/Connection.php', lineno: 800, function: 'run', in_app: false },
        ],
        causes: [
            { type: 'PDOException', value: 'duplicate key value', stacktrace: [] },
            { type: 'RuntimeException', value: 'older', stacktrace: [] },
        ],
    },
});

let server;
let base;

before(async () => {
    server = createServer((req, res) => {
        const url = new URL(req.url, 'http://stub');
        requests.push(url);
        const json = (status, body) => {
            res.writeHead(status, { 'Content-Type': 'application/json' });
            res.end(JSON.stringify(body));
        };

        if (req.headers.authorization !== `Bearer ${TOKEN}`) return json(401, { message: 'Unauthenticated.' });

        let m;
        if (url.pathname === '/api/v1/projects/shop/issues') {
            // Ignores per_page, like a server older than that change: 1 issue per page.
            const all = [...issues.values()].sort((a, b) => b.last_seen_at.localeCompare(a.last_seen_at));
            const page = Number(url.searchParams.get('page') ?? 1);
            return json(200, { data: all.slice(page - 1, page), meta: { current_page: page, last_page: Math.max(all.length, 1) } });
        }
        if (url.pathname === '/api/v1/projects/shop/events' && (m = url.searchParams.get('group_id'))) {
            return json(200, { data: [{ id: eventDetail(Number(m)).data.id }], meta: { last_page: 1 } });
        }
        if ((m = url.pathname.match(/^\/api\/v1\/projects\/shop\/events\/0{8}-0{4}-4000-8000-0{11}(\d)$/))) {
            return json(200, eventDetail(Number(m[1])));
        }
        return json(404, { message: 'Not found.' });
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    base = `http://127.0.0.1:${server.address().port}`;
});

after(() => server.close());

/** A host repo with .mcp.json pointing at the stub, and an empty HOME. */
const host = () => {
    const dir = mkdtempSync(join(tmpdir(), 'wt-watch-'));
    mkdirSync(join(dir, 'repo'));
    mkdirSync(join(dir, 'home'));
    writeFileSync(join(dir, 'repo/.mcp.json'), JSON.stringify({
        mcpServers: {
            watchtower: { type: 'http', url: `${base}/mcp/shop`, headers: { Authorization: 'Bearer ${WATCHTOWER_TOKEN}' } },
            other: { type: 'http', url: 'https://elsewhere.example/mcp/x' },
        },
    }));
    return dir;
};

const run = (dir, args, env = {}) => new Promise((resolve) => {
    execFile('bash', [SCRIPT, ...args], {
        cwd: join(dir, 'repo'),
        env: { PATH: process.env.PATH, HOME: join(dir, 'home'), TZ: 'UTC', WATCHTOWER_TOKEN: TOKEN, WATCHTOWER_STATE: join(dir, 'state.json'), ...env },
    }, (error, stdout, stderr) => resolve({ code: error ? error.code : 0, stdout, stderr }));
});

test('a watch: baseline, quiet tick, then new and seen-again issues', async () => {
    const dir = host();
    issues.clear();
    issues.set(1, issue(1, '2026-11-30T09:00:00.000000Z'));
    issues.set(2, issue(2, '2026-11-30T09:10:00.000000Z'));

    const init = await run(dir, ['--init', '--window', '2h', '--may-fix', 'ship', '--deployed-at', '2026-11-30T16:45:00+07:00']);
    assert.equal(init.code, 0, init.stderr);
    assert.match(init.stdout, /baseline: shop 2 open/);
    const state = JSON.parse(readFileSync(join(dir, 'state.json'), 'utf8'));
    assert.deepEqual(Object.keys(state.projects.shop.issues).sort(), ['1', '2']);
    assert.equal(state.may_fix, 'ship');
    assert.equal(state.deployed_at, '2026-11-30T09:45:00Z');

    const quiet = await run(dir, []);
    assert.equal(quiet.code, 0, quiet.stderr);
    assert.match(quiet.stdout, /tick 1: 0 new or seen again {2}quiet ticks: 1/);
    assert.ok(requests.at(-1).searchParams.get('since'), 'a tick only asks for recently seen issues');
    assert.equal(requests.at(-1).searchParams.get('environment'), 'production');

    issues.set(2, issue(2, '2026-11-30T10:20:00.000000Z'));
    issues.set(3, issue(3, '2026-11-30T10:25:00.000000Z'));
    const hit = await run(dir, []);
    assert.equal(hit.code, 10, hit.stderr);
    assert.match(hit.stdout, /\[shop\] #3 NEW {2}users=2 events=5 level=error/);
    assert.match(hit.stdout, /\[shop\] #2 AGAIN/);
    assert.doesNotMatch(hit.stdout, /#1 /);
    assert.match(hit.stdout, /php\.laravel release=abc1234def56 at=11-30 09:30 {2}BEFORE LAST DEPLOY/);
    assert.match(hit.stdout, /POST https:\/\/shop\.example\/orders\/3/);
    assert.match(hit.stdout, /QueryException: SQLSTATE\[23000\]: duplicate key/);
    assert.match(hit.stdout, /at app\/Models\/Order\.php:42 in total\(\) {2}<- {2}app\/Http\/Controllers\/OrderController\.php:88 in store\(\)/);
    assert.match(hit.stdout, /caused by PDOException: duplicate key value \(\+1 more\)/);
    assert.match(hit.stdout, /https:\/\/watchtower\.example\/issues\/3/);

    const notified = await run(dir, ['--notified', '3']);
    assert.equal(notified.code, 0, notified.stderr);
    assert.match(notified.stdout, /notified: #3/);

    const again = await run(dir, []);
    assert.equal(again.code, 0, again.stderr);
    assert.match(again.stdout, /tick 3: 0 new/);

    issues.set(3, issue(3, '2026-11-30T10:40:00.000000Z'));
    const repeat = await run(dir, []);
    assert.match(repeat.stdout, /#3 AGAIN \(notified\)/);
});

test('--all digests every open issue without touching state', async () => {
    const dir = host();
    issues.clear();
    issues.set(4, issue(4, '2026-11-30T09:00:00.000000Z'));
    const all = await run(dir, ['--all']);
    assert.equal(all.code, 10, all.stderr);
    assert.match(all.stdout, /\[shop\] #4 OPEN/);
    assert.match(all.stdout, /1 open issue\(s\) in production/);
});

test('an elapsed window ends the watch with exit 3', async () => {
    const dir = host();
    issues.clear();
    assert.equal((await run(dir, ['--init', '--window', '0m'])).code, 0);
    const tick = await run(dir, []);
    assert.equal(tick.code, 3, tick.stderr);
    assert.match(tick.stdout, /window: over/);
});

test('missing setup exits 2 and says what is missing', async () => {
    const dir = host();

    const noToken = await run(dir, ['--init'], { WATCHTOWER_TOKEN: '' });
    assert.equal(noToken.code, 2);
    assert.match(noToken.stderr, /no token/);

    const badToken = await run(dir, ['--init'], { WATCHTOWER_TOKEN: 'wrong' });
    assert.equal(badToken.code, 2);
    assert.match(badToken.stderr, /token rejected \(HTTP 401\)/);

    writeFileSync(join(dir, 'repo/.mcp.json'), '{"mcpServers":{}}');
    const noProject = await run(dir, ['--init']);
    assert.equal(noProject.code, 2);
    assert.match(noProject.stderr, /no Watchtower project/);

    const noState = await run(dir, []);
    assert.equal(noState.code, 2);
    assert.match(noState.stderr, /run --init first/);
});

test('reads the token from ~/.watchtower/token', async () => {
    const dir = host();
    issues.clear();
    mkdirSync(join(dir, 'home/.watchtower'));
    writeFileSync(join(dir, 'home/.watchtower/token'), `${TOKEN}\n`);
    const init = await run(dir, ['--init'], { WATCHTOWER_TOKEN: '' });
    assert.equal(init.code, 0, init.stderr);
});
