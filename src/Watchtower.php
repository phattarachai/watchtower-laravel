<?php

declare(strict_types=1);

namespace Phattarachai\WatchtowerLaravel;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Phattarachai\WatchtowerLaravel\Replay\ReplayContext;
use Phattarachai\WatchtowerLaravel\Replay\ReplayMode;

/**
 * Registration surface for the host application:
 *
 *   Watchtower::auth(fn ($request) => $request->user()?->isAdmin());
 *   Watchtower::recordReplaysWhen(fn ($request) => ! $request->routeIs('checkout.*'));
 *   Watchtower::recordReplaysWhen(fn ($request, ?ReplayContext $replay) => $flags->targeted($replay?->userId() ?? $request->user()?->id)
 *       ? ReplayMode::Session
 *       : ReplayMode::Buffer);
 */
final class Watchtower
{
    public const string VERSION = '1.5.1';

    /** @var (Closure(Request): bool)|null */
    private static ?Closure $authUsing = null;

    /** @var (Closure(Request, ?ReplayContext): (bool|ReplayMode|string|null))|null */
    private static ?Closure $recordReplaysUsing = null;

    /**
     * @param  Closure(Request): bool  $callback
     */
    public static function auth(Closure $callback): void
    {
        self::$authUsing = $callback;
    }

    public static function check(Request $request): bool
    {
        if (app()->environment('local')) {
            return true;
        }

        if (self::$authUsing instanceof Closure) {
            return (bool) call_user_func(self::$authUsing, $request);
        }

        return Gate::has('viewWatchtower') && Gate::allows('viewWatchtower');
    }

    /** Reset the registered callback. Test seam. */
    public static function flushAuth(): void
    {
        self::$authUsing = null;
    }

    /**
     * Decide whether, and how, a replay is recorded. The callback runs twice:
     *
     * - while a page renders `@watchtowerUser`, with `$replay` null: the answer
     *   sets the sample rates the browser starts with;
     * - in standalone mode, for every replay segment the ingest receives, with
     *   the segment's ReplayContext: the answer is enforced there too, so a
     *   flag switched off stops replays already running.
     *
     * Answer `false`/`ReplayMode::Off` to record nothing, `ReplayMode::Buffer`
     * (or 'buffer') for on-error replays only, `ReplayMode::Session` (or
     * 'session') to record the whole session, or `true` for the configured
     * sample rates.
     *
     * @param  Closure(Request, ?ReplayContext): (bool|ReplayMode|string|null)  $callback
     */
    public static function recordReplaysWhen(Closure $callback): void
    {
        self::$recordReplaysUsing = $callback;
    }

    public static function recordsReplay(Request $request): bool
    {
        return self::replayMode($request)->records();
    }

    /**
     * The mode the callback picked, or null when there is no callback or it
     * answered `true`: the configured sample rates apply, and the ingest
     * accepts every replay type.
     */
    public static function replayModeOrNull(Request $request, ?ReplayContext $replay = null): ?ReplayMode
    {
        if (! self::$recordReplaysUsing instanceof Closure) {
            return null;
        }

        $answer = call_user_func(self::$recordReplaysUsing, $request, $replay);

        return $answer === true ? null : ReplayMode::resolve($answer);
    }

    public static function replayMode(Request $request, ?ReplayContext $replay = null): ReplayMode
    {
        return self::replayModeOrNull($request, $replay) ?? ReplayMode::Session;
    }

    /** Reset the replay veto. Test seam. */
    public static function flushRecordReplaysWhen(): void
    {
        self::$recordReplaysUsing = null;
    }
}
