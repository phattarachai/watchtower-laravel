<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Session Replay in standalone mode: one row per replay, one per stored
 * segment, the per-project switch, and the event → replay link. The recording
 * itself lives on the `watchtower.server.replay.disk` filesystem disk.
 */
return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('watchtower.server.connection');
    }

    public function up(): void
    {
        $schema = Schema::connection($this->getConnection());

        $schema->table('watchtower_projects', function (Blueprint $table): void {
            $table->boolean('replays_enabled')->default(false)->after('is_active');
        });

        $schema->table('watchtower_events', function (Blueprint $table): void {
            $table->uuid('replay_id')->nullable()->index();
        });

        $schema->create('watchtower_replays', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('project_id')->constrained('watchtower_projects')->cascadeOnDelete();
            $table->string('replay_type', 16);
            $table->timestamp('started_at');
            $table->timestamp('last_segment_at')->index();
            $table->timestamp('recording_started_at', precision: 3)->nullable();
            $table->timestamp('recording_ended_at', precision: 3)->nullable();
            $table->unsignedInteger('segment_count')->default(0);
            $table->unsignedBigInteger('bytes')->default(0);
            $table->json('urls')->nullable();
            $table->json('error_ids')->nullable();
            $table->string('environment', 64)->nullable();
            $table->string('release', 200)->nullable();
            $table->string('platform', 32)->nullable();
            $table->string('sdk_name', 100)->nullable();
            $table->string('sdk_version', 32)->nullable();
            $table->json('user')->nullable();
            $table->text('request_url')->nullable();
            $table->text('user_agent')->nullable();
            $table->string('truncated_reason', 32)->nullable();
            $table->timestamps();

            $table->index(['project_id', 'started_at']);
        });

        $schema->create('watchtower_replay_segments', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('replay_id')->constrained('watchtower_replays')->cascadeOnDelete();
            $table->unsignedInteger('segment_id');
            $table->string('encoding', 8);
            $table->unsignedInteger('bytes');
            $table->timestamp('segment_timestamp')->nullable();
            $table->timestamps();

            $table->unique(['replay_id', 'segment_id']);
        });
    }

    public function down(): void
    {
        $schema = Schema::connection($this->getConnection());

        $schema->dropIfExists('watchtower_replay_segments');
        $schema->dropIfExists('watchtower_replays');

        $schema->table('watchtower_events', function (Blueprint $table): void {
            $table->dropIndex(['replay_id']);
            $table->dropColumn('replay_id');
        });

        $schema->table('watchtower_projects', function (Blueprint $table): void {
            $table->dropColumn('replays_enabled');
        });
    }
};
