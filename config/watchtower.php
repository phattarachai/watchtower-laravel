<?php

declare(strict_types=1);
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return [
    'dsn' => env('WATCHTOWER_DSN', env('SENTRY_LARAVEL_DSN')),

    // relay      — forward every envelope to the central Watchtower server.
    // standalone — store and process events in this app's own database.
    // dual       — store locally AND forward upstream.
    'mode' => env('WATCHTOWER_MODE', 'relay'),

    'server' => [
        // null = the host application's default database connection.
        'connection' => env('WATCHTOWER_DB_CONNECTION'),

        // URL prefix for the embedded ingest endpoints and (later) the UI.
        // A project DSN reads `scheme://key@host/<path>/<project id>` — the
        // Sentry SDK appends `/api/<project id>` to the prefix itself.
        'path' => env('WATCHTOWER_PATH', 'watchtower'),

        'retention_days' => (int) env('WATCHTOWER_RETENTION_DAYS', 90),

        // How this app's own exceptions reach the embedded store.
        // 'transport' — swap the Sentry SDK transport for an in-process one:
        //               no HTTP request, no queue worker needed to ingest.
        // 'loopback'  — leave the SDK's HTTP transport alone; the event travels
        //               over the network back into this app's ingest route.
        // false       — do not self-capture at all.
        'self_capture' => env('WATCHTOWER_SELF_CAPTURE', 'transport'),

        // The embedded MCP server mounted at /{path}/mcp. Requires laravel/mcp;
        // the provider skips registration when the package is absent.
        'mcp' => [
            'enabled' => filter_var(env('WATCHTOWER_MCP_ENABLED', true), FILTER_VALIDATE_BOOL),
            'middleware' => ['throttle:60,1'],

            // The MCP server authenticates with a project's MCP token
            // (`watchtower:project mcp-token`). While this is true it also
            // still accepts the project's public DSN key, logging a
            // deprecation; that key ships to every browser, so set false once
            // your .mcp.json sends the MCP token. Defaults to false in v2.
            'legacy_keys' => filter_var(env('WATCHTOWER_MCP_LEGACY_KEYS', true), FILTER_VALIDATE_BOOL),
        ],

        // A read-only endpoint, GET /{path}/api/v1/fix-candidates, for a tool that
        // collects the unresolved errors of one or more projects. It has its own
        // tokens (`watchtower:read-token`), which can't reach the MCP server or
        // change anything, and it never answers with users, cookies, headers,
        // request bodies or breadcrumbs. Off unless you turn it on.
        'read_api' => [
            'enabled' => filter_var(env('WATCHTOWER_READ_API_ENABLED', false), FILTER_VALIDATE_BOOL),
            'middleware' => ['throttle:30,1'],
        ],

        // Where ProcessEventJob runs. null = the host's default connection and
        // queue. Recommended: a dedicated queue (WATCHTOWER_QUEUE_NAME=watchtower)
        // with its own Horizon supervisor, so a burst of error events can never
        // starve — or be starved by — the app's own jobs. Only set it once a
        // worker listens on that queue, or events will sit unprocessed.
        'queue' => [
            'connection' => env('WATCHTOWER_QUEUE_CONNECTION'),
            'name' => env('WATCHTOWER_QUEUE_NAME'),
        ],

        // The embedded Inertia UI mounted under the same `path` prefix. The
        // AuthorizeUi middleware is always appended by the service provider,
        // so the gate can never be forgotten by editing `middleware`.
        'ui' => [
            'enabled' => filter_var(env('WATCHTOWER_UI_ENABLED', true), FILTER_VALIDATE_BOOL),

            'domain' => env('WATCHTOWER_UI_DOMAIN'),

            'middleware' => ['web'],

            // 'auto' follows the host: dark under a `.dark` ancestor (the
            // Laravel starter kits set it on <html>), light otherwise.
            // 'light' or 'dark' pins the UI whatever the host does.
            'theme' => env('WATCHTOWER_UI_THEME', 'auto'),

            // Where a *guest* is sent when the gate says no. A route name
            // (preferred) or a URL; null 403s instead, and so does a
            // signed-in user the gate still rejects.
            'redirect_guests_to' => env('WATCHTOWER_UI_LOGIN_ROUTE', 'login'),
        ],

        // Per-minute event budgets, applied on every ingest path — HTTP, the
        // relay and in-process self-capture. Events over budget are not queued;
        // they still count on their issue group. 0 disables a budget.
        'rate_limit_per_min' => (int) env('WATCHTOWER_RATE_LIMIT_PER_MIN', 300),
        'rate_limit_per_fingerprint_per_min' => (int) env('WATCHTOWER_RATE_LIMIT_PER_FINGERPRINT_PER_MIN', 20),

        // Largest accepted envelope body, as sent (possibly gzipped).
        'max_payload_bytes' => (int) env('WATCHTOWER_MAX_PAYLOAD_BYTES', 1_048_576),

        // Every event is trimmed to this JSON size before it is queued: long
        // strings are capped at max_string_bytes, then breadcrumbs, extra, the
        // request body and frame locals go until it fits. 0 disables trimming.
        'max_event_bytes' => (int) env('WATCHTOWER_MAX_EVENT_BYTES', 200_000),
        'max_string_bytes' => (int) env('WATCHTOWER_MAX_STRING_BYTES', 8_192),

        // Once this many jobs wait on the Watchtower queue (no worker, or one
        // that can't keep up), new events are counted on their issue instead of
        // queued, so a dead Horizon can't fill Redis. 0 disables the check.
        'max_queue_depth' => (int) env('WATCHTOWER_MAX_QUEUE_DEPTH', 5_000),

        // Session Replay storage (standalone mode). Each segment the browser
        // SDK sends is written to this filesystem disk exactly as received
        // (zlib-compressed rrweb JSON) under `path`, inside the request: no
        // queue, nothing in Redis beyond the rate-limit counter. A project
        // records only once its replay switch is on (Settings, or
        // `watchtower:project replays-on <project>`). A segment over
        // max_segment_bytes, or one that would push its replay past
        // max_replay_bytes / max_segments, gets 413, which ends that replay
        // in the SDK. Pruned by `watchtower:prune` after retention_days.
        'replay' => [
            'disk' => env('WATCHTOWER_REPLAY_DISK', 'local'),
            'path' => env('WATCHTOWER_REPLAY_PATH', 'watchtower/replays'),
            'retention_days' => (int) env('WATCHTOWER_REPLAY_RETENTION_DAYS', 30),
            'rate_limit_per_min' => (int) env('WATCHTOWER_REPLAY_RATE_LIMIT_PER_MIN', 600),
            'max_segment_bytes' => (int) env('WATCHTOWER_REPLAY_MAX_SEGMENT_BYTES', 5 * 1_048_576),
            'max_replay_bytes' => (int) env('WATCHTOWER_REPLAY_MAX_REPLAY_BYTES', 50 * 1_048_576),
            'max_segments' => (int) env('WATCHTOWER_REPLAY_MAX_SEGMENTS', 1_000),
        ],

        // Drop browser events whose User-Agent is a crawler (Googlebot,
        // GoogleOther, bingbot, …), for clients older than the SDK-side filter.
        // Server-side events and HeadlessChrome browser tests still report.
        'drop_bot_events' => filter_var(env('WATCHTOWER_DROP_BOT_EVENTS', true), FILTER_VALIDATE_BOOL),

        'ingest' => [
            // Top-level keys retained from a Sentry event payload. Anything
            // else is dropped before the row is written.
            'allowed_event_fields' => [
                'event_id', 'timestamp', 'platform', 'level', 'logger',
                'transaction', 'server_name', 'release', 'environment',
                'message', 'exception', 'request', 'user', 'contexts',
                'tags', 'extra', 'breadcrumbs', 'sdk', 'fingerprint',
            ],

            'allowed_context_keys' => [
                'os', 'runtime', 'browser', 'device',
                'laravel', 'livewire', 'job', 'trace',
            ],

            'scrub' => [
                // x-csrf-token, x-xsrf-token, _token and the XSRF-TOKEN cookie are
                // always scrubbed on top of these lists.
                'header_keys' => ['cookie', 'authorization', 'x-csrf-token', 'x-xsrf-token', 'x-api-key', 'x-auth-token'],
                'body_keys' => ['password', 'pwd', 'passwd', 'token', '_token', 'secret', 'api_key', 'access_token', 'refresh_token', 'authorization'],
                'placeholder' => '[Filtered]',

                // Strip row values out of SQL error messages — Laravel's
                // QueryException inlines every binding into its message — and
                // drop `bindings` from query breadcrumbs. The query template
                // still arrives in the SQL breadcrumbs.
                'redact_sql_values' => filter_var(env('WATCHTOWER_REDACT_SQL_VALUES', true), FILTER_VALIDATE_BOOL),
            ],
        ],
    ],

    'relay' => [
        'enabled' => env('WATCHTOWER_RELAY_ENABLED', true),
        'path' => env('WATCHTOWER_RELAY_PATH', '/api/watchtower-relay'),
        'timeout' => (int) env('WATCHTOWER_RELAY_TIMEOUT', 5),
        'async' => filter_var(env('WATCHTOWER_RELAY_ASYNC', false), FILTER_VALIDATE_BOOL),
        'queue' => env('WATCHTOWER_RELAY_QUEUE'),
    ],

    // Session Replay (relay and standalone): the browser SDK records a masked
    // DOM replay and sends it through the relay route, to the central
    // Watchtower (relay) or to this app's own store (standalone, see
    // `server.replay`). Both rates are 0..1 and 0 turns replay off. Gate
    // routes or users, or pick on-error vs full-session recording, with
    // Watchtower::recordReplaysWhen().
    'replay' => [
        'session_sample_rate' => (float) env('WATCHTOWER_REPLAY_SESSION_SAMPLE_RATE', 0),
        'on_error_sample_rate' => (float) env('WATCHTOWER_REPLAY_ON_ERROR_SAMPLE_RATE', 0),
    ],

    'forwarder' => [
        'verify_ssl' => filter_var(env('WATCHTOWER_VERIFY_SSL', true), FILTER_VALIDATE_BOOL),
        'connect_timeout' => (float) env('WATCHTOWER_CONNECT_TIMEOUT', 3),

        // gzip envelopes the browser sent uncompressed (bodies of 1 KB and up)
        // before forwarding them upstream.
        'gzip' => filter_var(env('WATCHTOWER_FORWARD_GZIP', true), FILTER_VALIDATE_BOOL),
    ],

    'user_context' => [
        'enabled' => filter_var(env('WATCHTOWER_USER_CONTEXT', true), FILTER_VALIDATE_BOOL),

        // 'auto' walks every guard configured in config/auth.php. Override with
        // a comma-separated list (e.g. 'admin,web') to control priority — the
        // first authenticated guard wins.
        'guards' => env('WATCHTOWER_USER_CONTEXT_GUARDS', 'auto'),

        // Explicit list — subset of: id, email, name, ip_address. Drop fields
        // here to opt out of attaching them to Sentry's user scope.
        //
        // Empty array [] means "auto-discover": send every attribute on the
        // Eloquent user model EXCEPT (a) anything in the model's $hidden array
        // and (b) the package's built-in deny-list (password, remember_token,
        // two_factor_*, api_token, password_hash). Sentry maps id/email/
        // username natively; other columns land in user.metadata.
        'fields' => [],
    ],

    'before_send' => [
        'enabled' => filter_var(env('WATCHTOWER_BEFORE_SEND', true), FILTER_VALIDATE_BOOL),

        // Exceptions in this list are dropped at the SDK before egress — they
        // never reach Watchtower. Extend per project; don't subtract unless
        // you actually want validation / auth-fail / 404 noise in the inbox.
        'ignored_exceptions' => [
            ValidationException::class,
            AuthenticationException::class,
            AuthorizationException::class,
            ModelNotFoundException::class,
            TokenMismatchException::class,
            NotFoundHttpException::class,
            MethodNotAllowedHttpException::class,
            AccessDeniedHttpException::class,
            SuspiciousOperationException::class,
        ],

        // Case-insensitive keys to redact from event.request.data /
        // event.request.headers / event.extra. Values are replaced with
        // '[Filtered]'. The credit-card-shape regex is always applied on top,
        // as are x-csrf-token, x-xsrf-token and _token. Cookie values are
        // always filtered; their names are kept.
        'scrub_keys' => [
            'password', 'password_confirmation', 'current_password',
            'token', '_token', 'api_key', 'secret', 'authorization', 'cookie',
            'x-csrf-token', 'x-xsrf-token',
            'credit_card', 'card', 'cvv', 'cvc',
        ],

        // The same keys are scrubbed from query strings in event.request.url
        // and event.request.query_string (`?token=…` becomes
        // `?token=[Filtered]`), and a signed URL's `signature` always is.
        // A secret in the URL *path* needs a regex here: each match in
        // request.url / request.query_string becomes '[Filtered]', on error
        // events and sampled transactions alike. Use \K to keep the prefix:
        //   '#/feeds/\K[^/?]+#'  →  /feeds/[Filtered]/orders.csv
        'scrub_url_patterns' => [],
    ],
];
