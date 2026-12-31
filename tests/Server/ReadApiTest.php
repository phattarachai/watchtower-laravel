<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Phattarachai\WatchtowerLaravel\Server\Models\IssueGroup;
use Phattarachai\WatchtowerLaravel\Server\Models\Project;
use Phattarachai\WatchtowerLaravel\Server\Models\ReadToken;

function readCandidates(?string $token, string $query = ''): TestResponse
{
    return test()->getJson('/watchtower/api/v1/fix-candidates'.$query, $token === null ? [] : ['Authorization' => "Bearer {$token}"]);
}

/**
 * @param  list<Project>  $projects
 */
function readToken(array $projects, ?Carbon $expiresAt = null): string
{
    return ReadToken::mint('fleet', array_map(fn (Project $project): int => (int) $project->getKey(), $projects), $expiresAt ?? now()->addDay())[1];
}

beforeEach(function (): void {
    $this->project = makeWatchtowerProject(['slug' => 'shop']);
});

it('lists the unresolved deployed errors of the projects the token names, and no other', function (): void {
    $second = makeWatchtowerProject(['slug' => 'storefront']);
    $loud = makeWatchtowerGroup($second, ['event_count' => 40]);
    $quiet = makeWatchtowerGroup($this->project, ['event_count' => 2]);
    $foreign = makeWatchtowerGroup(makeWatchtowerProject(['slug' => 'secret']));
    $resolved = makeWatchtowerGroup($this->project, ['status' => IssueGroup::STATUS_RESOLVED]);
    $warning = makeWatchtowerGroup($this->project, ['level' => 'warning']);
    $old = makeWatchtowerGroup($this->project, ['last_seen_at' => now()->subDays(3)]);
    $local = makeWatchtowerGroup($this->project);
    array_map(makeWatchtowerEvent(...), [$loud, $quiet, $foreign, $resolved, $warning]);
    makeWatchtowerEvent($old, ['received_at' => now()->subDays(3)]);
    makeWatchtowerEvent($local, ['environment' => 'dev.local']);
    $token = readToken([$this->project, $second]);

    readCandidates($token)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('data.*.id', [$loud->id, $quiet->id])
        ->assertJsonPath('data.0.project.slug', 'storefront');
    readCandidates($token, '?since_hours=9999')->assertJsonPath('data.*.id', [$loud->id, $quiet->id, $old->id]);
});

it('skips a deactivated project', function (): void {
    makeWatchtowerEvent(makeWatchtowerGroup($this->project));
    $token = readToken([$this->project]);
    $this->project->update(['is_active' => false]);

    readCandidates($token)->assertOk()->assertJsonCount(0, 'data');
});

it('sends the stack trace but no user, header, cookie, body, query string or breadcrumb', function (): void {
    $group = makeWatchtowerGroup($this->project, ['title' => 'RuntimeException: no account for buyer@example.test']);
    makeWatchtowerEvent($group, payloadOverrides: [
        'server_name' => 'web-1',
        'exception' => ['values' => [['value' => 'no account for buyer@example.test, tel 081-234-5678 or 0812345678, id 1-1234-12345-12-1, at https://api.test/find?name=Somchai on 2026-12-31 10:20:30']]],
        'request' => ['url' => 'https://shop.test/checkout?token=url-secret', 'data' => ['note' => 'body-secret'], 'headers' => ['X-Thing' => 'header-secret'], 'cookies' => ['s' => 'cookie-secret']],
        'user' => ['id' => 7, 'email' => 'user-secret@example.test', 'username' => 'user-secret'],
        'breadcrumbs' => ['values' => [['message' => 'crumb-secret']]],
        'extra' => ['x' => 'extra-secret'],
    ]);

    $response = readCandidates(readToken([$this->project]))->assertOk()->assertJsonPath('data.0.server_name', 'web-1');

    expect($response->getContent())->not->toContain('secret', 'buyer@', '081-234', '0812345678', '12345-12', 'Somchai')
        ->and($response->json('data.0.title'))->toBe('RuntimeException: no account for [email]')
        ->and($response->json('data.0.prompt'))->toContain('app/Http/Controllers/HomeController.php:42', 'https://api.test/find', '2026-12-31 10:20:30')
        ->and(array_keys($response->json('data.0')))->toBe(['id', 'title', 'level', 'event_count', 'user_count', 'first_seen_at', 'last_seen_at', 'last_status_change_at', 'environment', 'server_name', 'permalink', 'project', 'prompt']);
});

it('takes only a valid read token, in the header', function (): void {
    $token = readToken([$this->project]);

    readCandidates(null)->assertUnauthorized();
    readCandidates('wrong')->assertUnauthorized();
    readCandidates(null, "?api_key={$token}&token={$token}")->assertUnauthorized();
    readCandidates($this->project->public_key)->assertUnauthorized();
    readCandidates($this->project->mintMcpToken())->assertUnauthorized();
    readCandidates(readToken([$this->project], now()->subMinute()))->assertUnauthorized();
    readCandidates($token)->assertOk();
});

it('is refused by the MCP server and by every other method', function (): void {
    $token = readToken([$this->project]);
    $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json, text/event-stream'];

    $this->postJson('/watchtower/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], $headers)->assertUnauthorized();
    $this->postJson('/watchtower/api/v1/fix-candidates', [], $headers)->assertMethodNotAllowed();
});

it('limits the request rate', function (): void {
    foreach (range(1, 30) as $ignored) {
        readCandidates('wrong')->assertUnauthorized();
    }

    readCandidates('wrong')->assertTooManyRequests();
});

it('records when and from where a token was used', function (): void {
    readCandidates(readToken([$this->project]));

    expect(ReadToken::query()->sole())->last_used_ip->toBe('127.0.0.1')->last_used_at->not->toBeNull();
});

it('creates, lists and revokes tokens from the command line, storing only the hash', function (): void {
    $this->artisan('watchtower:read-token', ['action' => 'create', 'name' => 'fleet', '--project' => ['shop'], '--days' => '30'])
        ->expectsOutputToContain('wt_read_')->assertSuccessful();

    $token = ReadToken::query()->sole();
    expect($token->token_hash)->toHaveLength(64)->not->toStartWith('wt_read_')
        ->and($token->project_ids)->toBe([$this->project->id])
        ->and((int) round(now()->diffInDays($token->expires_at)))->toBe(30);

    $this->artisan('watchtower:read-token')->expectsOutputToContain('shop')->assertSuccessful();
    $this->artisan('watchtower:read-token', ['action' => 'revoke', 'name' => (string) $token->id])->assertSuccessful();
    expect(ReadToken::query()->count())->toBe(0);
});

it('refuses a token without a project, for an unknown project or without an expiry in range', function (array $options): void {
    $this->artisan('watchtower:read-token', ['action' => 'create', 'name' => 'fleet', ...$options])->assertFailed();

    expect(ReadToken::query()->count())->toBe(0);
})->with([
    'no project' => [[]],
    'unknown project' => [['--project' => ['nope']]],
    'no expiry' => [['--project' => ['shop'], '--days' => '0']],
    'too long' => [['--project' => ['shop'], '--days' => '3650']],
]);
