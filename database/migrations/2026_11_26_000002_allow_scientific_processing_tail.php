<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('run_scientific_processing', function (Blueprint $table): void {
            $table->text('continuation_snapshot')->nullable();
        });
        DB::statement("ALTER TABLE run_scientific_processing ADD CONSTRAINT rsp_tail_snapshot_valid CHECK (
            continuation_snapshot IS NULL OR jsonb_typeof(continuation_snapshot::jsonb) = 'object')");
        DB::statement('ALTER TABLE run_scientific_processing DROP CONSTRAINT rsp_valid');
        DB::statement('ALTER TABLE run_stages DROP CONSTRAINT rs_valid');
        DB::statement("ALTER TABLE run_scientific_processing ADD CONSTRAINT rsp_valid CHECK (
            fingerprint ~ '^[0-9a-f]{64}$' AND jsonb_typeof(snapshot::jsonb) = 'object'
            AND jsonb_exists(snapshot::jsonb, 'simulation_only') AND snapshot::jsonb->>'simulation_only' = 'true' AND generation > 0
            AND status IN ('waiting','active','interrupted','awaiting_p5_p6','completed','failed','cancelled','revoked')
            AND ((lease_token IS NULL) = (lease_expires_at IS NULL))
            AND requests_reserved >= 0 AND output_tokens_reserved >= 0 AND input_bytes >= 0 AND persisted_bytes >= 0
            AND (error_code IS NULL OR error_code ~ '^[a-z][a-z0-9_]{0,63}$'))");
        DB::statement("ALTER TABLE run_stages ADD CONSTRAINT rs_valid CHECK (
            ((stage IN ('F2.4','P1') AND run_document_id IS NOT NULL) OR (stage IN ('P2','P3','P4','P5','P6') AND run_document_id IS NULL))
            AND state IN ('pending','prepared','sending','response_recorded','completed','failed','uncertain','blocked')
            AND position > 0 AND deliveries >= 0 AND persisted_bytes >= 0
            AND (state <> 'completed' OR (error_code IS NULL AND result_body IS NOT NULL AND result_sha256 IS NOT NULL AND completed_at IS NOT NULL))
            AND (state NOT IN ('sending','response_recorded','uncertain') OR (sending_at IS NOT NULL AND request_body IS NOT NULL))
            AND (state <> 'response_recorded' OR (response_body IS NOT NULL AND response_sha256 IS NOT NULL AND http_status IS NOT NULL))
            AND (error_code IS NULL OR error_code ~ '^[a-z][a-z0-9_]{0,63}$'))");
    }

    public function down(): void
    {
        throw new RuntimeException('Scientific processing tail migration cannot be rolled back: preserve the schema, snapshots and history.');
    }
};
