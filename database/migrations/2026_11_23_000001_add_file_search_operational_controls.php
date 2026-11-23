<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('file_search_provider_controls', function (Blueprint $table): void {
            $table->string('provider_project_key', 29)->primary();
            $table->jsonb('policy_snapshot');
            $table->timestampTz('next_request_at', 6)->nullable();
            $table->timestampTz('paused_until', 6)->nullable();
            $table->string('pause_code', 64)->nullable();
            $table->unsignedBigInteger('busy_run_id')->nullable();
            $table->unsignedBigInteger('busy_intent_id')->nullable();
            $table->uuid('busy_token')->nullable()->unique();
            $table->timestampTz('busy_since', 6)->nullable();
            $table->timestampTz('created_at', 6);
            $table->timestampTz('updated_at', 6);
            $table->index(['paused_until', 'next_request_at'], 'fspc_due_index');
        });
        Schema::table('run_file_search', function (Blueprint $table): void {
            $table->string('provider_project_key', 29)->nullable();
            $table->foreign('provider_project_key', 'rfs_provider_fk')->references('provider_project_key')->on('file_search_provider_controls')->restrictOnDelete()->restrictOnUpdate();
            $table->unsignedBigInteger('requested_by_user_id')->nullable();
            $table->foreign('requested_by_user_id', 'rfs_requester_fk')->references('id')->on('users')->restrictOnDelete()->restrictOnUpdate();
            $table->timestampTz('requested_at', 6)->nullable();
            $table->jsonb('execution_policy_snapshot')->nullable();
            $table->timestampTz('next_action_at', 6)->nullable();
            $table->uuid('lease_token')->nullable()->unique();
            $table->timestampTz('lease_expires_at', 6)->nullable();
            $table->text('verification_checkpoint')->nullable();
            $table->unique(['run_id', 'provider_project_key'], 'rfs_run_provider_unique');
            $table->unique(['run_id', 'lease_token'], 'rfs_run_lease_unique');
            $table->index(['next_action_at', 'lease_expires_at'], 'rfs_operational_due_index');
        });
        Schema::table('file_search_operations', fn (Blueprint $table) => $table->unique(['id', 'run_id'], 'fso_id_run_unique'));
        Schema::table('file_search_provider_controls', function (Blueprint $table): void {
            $table->foreign(['busy_run_id', 'provider_project_key'], 'fspc_run_scope_fk')->references(['run_id', 'provider_project_key'])->on('run_file_search')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign(['busy_intent_id', 'busy_run_id'], 'fspc_intent_run_fk')->references(['id', 'run_id'])->on('file_search_operations')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign(['busy_run_id', 'busy_token'], 'fspc_run_lease_fk')->references(['run_id', 'lease_token'])->on('run_file_search')->restrictOnDelete()->restrictOnUpdate();
        });

        DB::statement("ALTER TABLE file_search_provider_controls ADD CONSTRAINT fspc_project_valid CHECK (provider_project_key ~ '^projects/[1-9][0-9]{0,19}$')");
        DB::statement("ALTER TABLE file_search_provider_controls ADD CONSTRAINT fspc_shape_valid CHECK (
            num_nonnulls(busy_run_id, busy_intent_id, busy_token, busy_since) IN (0,4)
            AND (paused_until IS NULL OR pause_code IS NOT NULL)
            AND (pause_code IS NULL OR pause_code ~ '^[a-z][a-z0-9_]{0,63}$')
            AND updated_at >= created_at
            AND (busy_since IS NULL OR busy_since BETWEEN created_at AND updated_at)
            AND (next_request_at IS NULL OR next_request_at >= created_at)
            AND (paused_until IS NULL OR paused_until >= created_at))");
        DB::statement('ALTER TABLE run_file_search ADD CONSTRAINT rfs_operational_shape CHECK (
            num_nonnulls(provider_project_key, requested_by_user_id, requested_at, execution_policy_snapshot) IN (0,4)
            AND (requested_at IS NOT NULL OR num_nonnulls(next_action_at, lease_token, lease_expires_at, verification_checkpoint) = 0)
            AND num_nonnulls(lease_token, lease_expires_at) IN (0,2)
            AND (requested_at IS NULL OR requested_at BETWEEN created_at AND updated_at)
            AND (next_action_at IS NULL OR next_action_at >= requested_at)
            AND (lease_expires_at IS NULL OR lease_expires_at > requested_at)
            AND (verification_checkpoint IS NULL OR octet_length(verification_checkpoint) BETWEEN 1 AND 32768))');

        // Literal v1 database contract: never depend on mutable application configuration.
        $keys = ['version', 'max_concurrent_requests', 'min_request_interval_seconds', 'max_requests_per_window', 'request_window_seconds', 'max_requests_per_preparation', 'max_polls_per_document', 'max_pages_per_verification', 'document_window_seconds', 'preparation_window_seconds', 'max_input_bytes', 'cleanup_request_reserve'];
        $keyArray = 'ARRAY['.implode(',', array_map(fn ($key) => "'{$key}'", $keys)).']';
        foreach (['file_search_provider_controls' => 'policy_snapshot', 'run_file_search' => 'execution_policy_snapshot'] as $table => $column) {
            $checks = ["jsonb_typeof({$column}) = 'object'", "jsonb_exists_all({$column}, {$keyArray})", "{$column} - {$keyArray} = '{}'::jsonb"];
            foreach ($keys as $key) {
                $check = "CASE WHEN jsonb_typeof({$column}->'{$key}') = 'number' AND ({$column}->>'{$key}') ~ '^[0-9]{1,10}$' THEN ({$column}->>'{$key}')::bigint BETWEEN ".($key === 'min_request_interval_seconds' ? '1' : '0').' AND 2147483647 ELSE false END';
                $checks[] = $key === 'min_request_interval_seconds' ? "({$column}->'{$key}' = 'null'::jsonb OR ({$check}))" : "({$check})";
            }
            $checks[] = "{$column}->>'version' = '1' AND {$column}->>'max_concurrent_requests' = '1'";
            foreach (['max_pages_per_verification' => 100, 'max_input_bytes' => 262144000] as $key => $max) {
                $checks[] = "({$column}->'{$key}') <= '{$max}'::jsonb";
            }
            foreach (['max_polls_per_document' => 'max_requests_per_preparation', 'max_pages_per_verification' => 'max_requests_per_preparation', 'cleanup_request_reserve' => 'max_requests_per_window', 'document_window_seconds' => 'preparation_window_seconds'] as $lower => $upper) {
                $checks[] = "({$column}->'{$lower}') <= ({$column}->'{$upper}')";
            }
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_policy_valid CHECK ({$column} IS NULL OR CASE WHEN jsonb_typeof({$column}) = 'object' THEN (".implode(' AND ', $checks).') ELSE false END)');
        }
        DB::statement("CREATE UNIQUE INDEX fso_mutation_fingerprint_unique ON file_search_operations (run_id, subject_key, kind, request_fingerprint) WHERE intent_id IS NULL AND kind IN ('create_store','start_upload','finish_upload')");
    }

    public function down(): void
    {
        Schema::table('file_search_provider_controls', function (Blueprint $table): void {
            $table->dropForeign('fspc_run_scope_fk');
            $table->dropForeign('fspc_intent_run_fk');
            $table->dropForeign('fspc_run_lease_fk');
        });
        DB::statement('DROP INDEX fso_mutation_fingerprint_unique');
        Schema::table('file_search_operations', fn (Blueprint $table) => $table->dropUnique('fso_id_run_unique'));
        DB::statement('ALTER TABLE run_file_search DROP CONSTRAINT rfs_operational_shape, DROP CONSTRAINT run_file_search_policy_valid');
        Schema::table('run_file_search', function (Blueprint $table): void {
            $table->dropForeign('rfs_provider_fk');
            $table->dropForeign('rfs_requester_fk');
            $table->dropUnique('rfs_run_provider_unique');
            $table->dropUnique('rfs_run_lease_unique');
            $table->dropUnique(['lease_token']);
            $table->dropIndex('rfs_operational_due_index');
            $table->dropColumn(['provider_project_key', 'requested_by_user_id', 'requested_at', 'execution_policy_snapshot', 'next_action_at', 'lease_token', 'lease_expires_at', 'verification_checkpoint']);
        });
        Schema::dropIfExists('file_search_provider_controls');
    }
};
