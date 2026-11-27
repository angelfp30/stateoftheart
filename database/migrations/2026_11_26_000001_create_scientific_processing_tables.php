<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('run_scientific_processing', function (Blueprint $table): void {
            $table->unsignedBigInteger('run_id')->primary();
            $table->foreign('run_id')->references('id')->on('analysis_runs')->restrictOnDelete()->restrictOnUpdate();
            $table->foreignId('requested_by_user_id')->constrained('users')->restrictOnDelete()->restrictOnUpdate();
            $table->text('snapshot'); // Preserve exact prompt/schema key order and existing content hashes.
            $table->string('fingerprint', 64);
            $table->string('status', 32)->default('waiting');
            $table->unsignedInteger('generation')->default(1);
            $table->timestampTz('next_action_at', 6)->nullable()->index();
            $table->uuid('lease_token')->nullable();
            $table->timestampTz('lease_expires_at', 6)->nullable();
            $table->timestampTz('deadline_at', 6)->nullable();
            $table->timestampTz('revoked_at', 6)->nullable();
            $table->unsignedInteger('requests_reserved')->default(0);
            $table->unsignedBigInteger('output_tokens_reserved')->default(0);
            $table->unsignedBigInteger('input_bytes')->default(0);
            $table->unsignedBigInteger('persisted_bytes')->default(0);
            $table->string('error_code', 64)->nullable();
            $table->timestampsTz(6);
        });
        DB::statement("ALTER TABLE run_scientific_processing ADD CONSTRAINT rsp_valid CHECK (
            fingerprint ~ '^[0-9a-f]{64}$' AND jsonb_typeof(snapshot::jsonb) = 'object'
            AND jsonb_exists(snapshot::jsonb, 'simulation_only') AND snapshot::jsonb->>'simulation_only' = 'true' AND generation > 0
            AND status IN ('waiting','active','interrupted','awaiting_p5_p6','failed','cancelled','revoked')
            AND ((lease_token IS NULL) = (lease_expires_at IS NULL))
            AND requests_reserved >= 0 AND output_tokens_reserved >= 0 AND input_bytes >= 0 AND persisted_bytes >= 0
            AND (error_code IS NULL OR error_code ~ '^[a-z][a-z0-9_]{0,63}$'))");
        Schema::create('run_stages', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('run_id');
            $table->unsignedBigInteger('run_document_id')->nullable();
            $table->foreign('run_id')->references('run_id')->on('run_scientific_processing')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign(['run_document_id', 'run_id'])->references(['id', 'run_id'])->on('run_documents')->restrictOnDelete()->restrictOnUpdate();
            $table->string('stage', 8);
            $table->unsignedSmallInteger('position');
            $table->string('state', 32)->default('pending');
            $table->jsonb('dependencies')->nullable();
            // Exact serialized bytes preserve hashes despite JSONB object key ordering.
            $table->text('request_body')->nullable();
            $table->string('request_sha256', 64)->nullable();
            $table->text('response_body')->nullable(); // base64, including invalid UTF-8 responses
            $table->string('response_sha256', 64)->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->text('result_body')->nullable();
            $table->string('result_sha256', 64)->nullable();
            $table->string('error_code', 64)->nullable();
            $table->unsignedInteger('deliveries')->default(0);
            $table->unsignedBigInteger('persisted_bytes')->default(0);
            $table->timestampTz('sending_at', 6)->nullable();
            $table->timestampTz('completed_at', 6)->nullable();
            $table->timestampsTz(6);
            $table->unique(['run_id', 'position']);
            $table->index(['run_id', 'state']);
        });
        DB::statement('CREATE UNIQUE INDEX rs_document_unit ON run_stages(run_id,stage,run_document_id) WHERE run_document_id IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX rs_global_unit ON run_stages(run_id,stage) WHERE run_document_id IS NULL');
        DB::statement("ALTER TABLE run_stages ADD CONSTRAINT rs_valid CHECK (
            ((stage IN ('F2.4','P1') AND run_document_id IS NOT NULL) OR (stage IN ('P2','P3','P4') AND run_document_id IS NULL))
            AND state IN ('pending','prepared','sending','response_recorded','completed','failed','uncertain','blocked')
            AND position > 0 AND deliveries >= 0 AND persisted_bytes >= 0
            AND (state <> 'completed' OR (error_code IS NULL AND result_body IS NOT NULL AND result_sha256 IS NOT NULL AND completed_at IS NOT NULL))
            AND (state NOT IN ('sending','response_recorded','uncertain') OR (sending_at IS NOT NULL AND request_body IS NOT NULL))
            AND (state <> 'response_recorded' OR (response_body IS NOT NULL AND response_sha256 IS NOT NULL AND http_status IS NOT NULL))
            AND (error_code IS NULL OR error_code ~ '^[a-z][a-z0-9_]{0,63}$'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('run_stages');
        Schema::dropIfExists('run_scientific_processing');
    }
};
