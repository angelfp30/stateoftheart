<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documents', fn (Blueprint $table) => $table->unique(['id', 'project_id']));
        Schema::create('analysis_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->constrained()->restrictOnDelete()->restrictOnUpdate();
            $table->uuid('idempotency_key');
            $table->string('input_fingerprint', 64);
            $table->text('topic_snapshot');
            $table->jsonb('configuration_snapshot');
            $table->string('status', 32)->default('queued');
            $table->string('error_code', 64)->nullable();
            $table->timestampTz('started_at', 6)->nullable();
            $table->timestampTz('interrupted_at', 6)->nullable();
            $table->timestampTz('finished_at', 6)->nullable();
            $table->timestampTz('created_at', 6);
            $table->timestampTz('updated_at', 6);
            $table->unique(['id', 'project_id']);
            $table->unique(['project_id', 'idempotency_key']);
            $table->index(['project_id', 'created_at', 'id']);
            $table->index(['status', 'updated_at']);
        });
        DB::statement("ALTER TABLE analysis_runs ADD CONSTRAINT analysis_runs_status_allowed CHECK (status IN ('queued', 'running', 'interrupted', 'completed', 'failed', 'cancelled'))");
        DB::statement("ALTER TABLE analysis_runs ADD CONSTRAINT analysis_runs_input_valid CHECK (topic_snapshot ~ '[^[:space:]]' AND input_fingerprint ~ '^[0-9a-f]{64}$' AND jsonb_typeof(configuration_snapshot) = 'object')");
        DB::statement("ALTER TABLE analysis_runs ADD CONSTRAINT analysis_runs_error_valid CHECK (error_code IS NULL OR error_code ~ '^[a-z][a-z0-9_]{0,63}$')");
        DB::statement("ALTER TABLE analysis_runs ADD CONSTRAINT analysis_runs_state_dates CHECK (
            (status = 'queued' AND started_at IS NULL AND interrupted_at IS NULL AND finished_at IS NULL AND error_code IS NULL)
            OR (status = 'running' AND started_at IS NOT NULL AND finished_at IS NULL AND error_code IS NULL)
            OR (status = 'interrupted' AND started_at IS NOT NULL AND interrupted_at IS NOT NULL AND finished_at IS NULL AND error_code IS NOT NULL)
            OR (status = 'completed' AND started_at IS NOT NULL AND finished_at IS NOT NULL AND error_code IS NULL)
            OR (status = 'failed' AND finished_at IS NOT NULL AND error_code IS NOT NULL)
            OR (status = 'cancelled' AND finished_at IS NOT NULL AND error_code IS NULL))");
        DB::statement('ALTER TABLE analysis_runs ADD CONSTRAINT analysis_runs_date_order CHECK (
            updated_at >= created_at
            AND (started_at IS NULL OR started_at >= created_at)
            AND (interrupted_at IS NULL OR (started_at IS NOT NULL AND interrupted_at >= started_at AND interrupted_at <= updated_at))
            AND (finished_at IS NULL OR (finished_at >= created_at AND (started_at IS NULL OR finished_at >= started_at) AND (interrupted_at IS NULL OR finished_at >= interrupted_at) AND finished_at <= updated_at))
            AND (started_at IS NULL OR started_at <= updated_at))');

        Schema::create('run_documents', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('run_id');
            $table->unsignedBigInteger('project_id');
            $table->unsignedBigInteger('document_id');
            $table->string('sha256_snapshot', 64);
            $table->string('original_name_snapshot');
            $table->bigInteger('size_snapshot');
            $table->string('mime_snapshot', 127);
            $table->smallInteger('position');
            $table->timestampTz('created_at', 6);
            $table->unique(['run_id', 'document_id']);
            $table->unique(['run_id', 'position']);
            $table->index(['document_id', 'project_id']);
            $table->index(['run_id', 'project_id']);
            $table->foreign(['run_id', 'project_id'])->references(['id', 'project_id'])->on('analysis_runs')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign(['document_id', 'project_id'])->references(['id', 'project_id'])->on('documents')->restrictOnDelete()->restrictOnUpdate();
        });
        DB::statement("ALTER TABLE run_documents ADD CONSTRAINT run_documents_snapshot_valid CHECK (sha256_snapshot ~ '^[0-9a-f]{64}$' AND original_name_snapshot ~ '[^[:space:]]' AND size_snapshot > 0 AND mime_snapshot = 'application/pdf' AND position > 0)");
    }

    public function down(): void
    {
        Schema::dropIfExists('run_documents');
        Schema::dropIfExists('analysis_runs');
        Schema::table('documents', fn (Blueprint $table) => $table->dropUnique(['id', 'project_id']));
    }
};
