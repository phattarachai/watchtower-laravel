<?php

declare(strict_types=1);

use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Support\Facades\Route;
use Phattarachai\WatchtowerLaravel\Server\Http\Controllers\FixCandidateController;
use Phattarachai\WatchtowerLaravel\Server\Http\Controllers\IngestController;
use Phattarachai\WatchtowerLaravel\Server\Http\Middleware\EnvelopeKeyAuth;
use Phattarachai\WatchtowerLaravel\Server\Http\Middleware\IngestRateLimit;
use Phattarachai\WatchtowerLaravel\Server\Http\Middleware\IngestSizeLimit;
use Phattarachai\WatchtowerLaravel\Server\Http\Middleware\ReadTokenAuth;

$prefix = trim((string) config('watchtower.server.path', 'watchtower'), '/');
$prefix = $prefix === '' ? '' : $prefix.'/';

Route::post($prefix.'api/{project}/envelope', IngestController::class)
    ->whereNumber('project')
    ->withoutMiddleware([VerifyCsrfToken::class])
    ->middleware([IngestSizeLimit::class, EnvelopeKeyAuth::class, IngestRateLimit::class])
    ->name('watchtower.server.ingest.envelope');

if (config('watchtower.server.read_api.enabled', false)) {
    Route::get($prefix.'api/v1/fix-candidates', FixCandidateController::class)
        ->middleware([...(array) config('watchtower.server.read_api.middleware', []), ReadTokenAuth::class])
        ->name('watchtower.server.fix-candidates');
}
