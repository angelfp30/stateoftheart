<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('run_documents', fn (Blueprint $table) => $table->unique(['id', 'run_id'], 'run_documents_id_run_unique'));

        Schema::create('run_file_search', function (Blueprint $table): void {
            $table->unsignedBigInteger('run_id')->primary();
            $table->foreign('run_id')->references('id')->on('analysis_runs')->restrictOnDelete()->restrictOnUpdate();
            $table->uuid('correlation_key')->unique();
            $table->string('preparation_status', 32)->default('pending');
            $table->string('cleanup_status', 32)->default('not_requested');
            $table->string('remote_store_name', 80)->nullable()->unique();
            $table->string('error_code', 64)->nullable();
            $table->timestampTz('ready_at', 6)->nullable();
            $table->timestampTz('cleaned_at', 6)->nullable();
            $table->timestampTz('created_at', 6);
            $table->timestampTz('updated_at', 6);
            $table->unique(['run_id', 'remote_store_name'], 'rfs_run_store_unique');
            $table->index(['preparation_status', 'updated_at'], 'rfs_preparation_index');
            $table->index(['cleanup_status', 'updated_at'], 'rfs_cleanup_index');
        });

        Schema::create('run_file_search_documents', function (Blueprint $table): void {
            $table->unsignedBigInteger('run_document_id')->primary();
            $table->unsignedBigInteger('run_id');
            $table->uuid('correlation_key')->unique();
            $table->string('status', 32)->default('pending');
            $table->string('provider_state', 32)->nullable();
            $table->string('remote_store_name', 80)->nullable();
            $table->string('remote_document_name', 160)->nullable()->unique();
            $table->string('remote_operation_name', 256)->nullable()->unique();
            $table->string('error_code', 64)->nullable();
            $table->timestampTz('active_at', 6)->nullable();
            $table->timestampTz('deleted_at', 6)->nullable();
            $table->timestampTz('created_at', 6);
            $table->timestampTz('updated_at', 6);
            $table->unique(['run_document_id', 'run_id'], 'rfsd_document_run_unique');
            $table->index(['run_id', 'status'], 'rfsd_run_status_index');
            $table->index(['run_id', 'remote_store_name'], 'rfsd_store_index');
            $table->foreign('run_id')->references('run_id')->on('run_file_search')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign(['run_document_id', 'run_id'], 'rfsd_selection_fk')->references(['id', 'run_id'])->on('run_documents')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign(['run_id', 'remote_store_name'], 'rfsd_store_fk')->references(['run_id', 'remote_store_name'])->on('run_file_search')->restrictOnDelete()->restrictOnUpdate();
        });

        Schema::create('file_search_operations', function (Blueprint $table): void {
            $table->id();
            $table->uuid('event_key')->unique();
            $table->unsignedBigInteger('run_id');
            $table->unsignedBigInteger('run_document_id')->nullable();
            $table->unsignedBigInteger('intent_id')->nullable();
            $table->string('subject_key', 64);
            $table->string('kind', 32);
            $table->string('state', 32);
            $table->string('request_fingerprint', 64)->nullable();
            $table->string('remote_store_name', 80)->nullable();
            $table->string('remote_resource_name', 256)->nullable();
            $table->smallInteger('http_status')->nullable();
            $table->string('error_code', 64)->nullable();
            // Unknown usage remains NULL. No experimental prices/reserves are inherited.
            $table->bigInteger('reported_tokens')->nullable();
            $table->decimal('reserved_usd', 16, 8)->nullable();
            $table->decimal('estimated_usd', 16, 8)->nullable();
            $table->timestampTz('created_at', 6);
            $table->index(['run_id', 'created_at', 'id'], 'fso_history_index');
            $table->index(['run_document_id', 'run_id'], 'fso_document_index');
            $table->index(['run_id', 'remote_store_name'], 'fso_store_index');
            $table->unique(['id', 'run_id', 'subject_key', 'kind'], 'fso_intent_identity_unique');
            $table->foreign('run_id')->references('run_id')->on('run_file_search')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign(['run_document_id', 'run_id'], 'fso_document_fk')->references(['run_document_id', 'run_id'])->on('run_file_search_documents')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign(['run_id', 'remote_store_name'], 'fso_store_fk')->references(['run_id', 'remote_store_name'])->on('run_file_search')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign(['intent_id', 'run_id', 'subject_key', 'kind'], 'fso_intent_fk')->references(['id', 'run_id', 'subject_key', 'kind'])->on('file_search_operations')->restrictOnDelete()->restrictOnUpdate();
        });

        DB::statement("ALTER TABLE run_file_search ADD CONSTRAINT rfs_status_valid CHECK (preparation_status IN ('pending','preparing','indexing','ready','paused','needs_review','failed','cancelled') AND cleanup_status IN ('not_requested','pending','running','needs_review','completed'))");
        DB::statement("ALTER TABLE run_file_search ADD CONSTRAINT rfs_store_valid CHECK (remote_store_name IS NULL OR remote_store_name ~ '^fileSearchStores/[a-z0-9-]{1,40}$')");
        DB::statement("ALTER TABLE run_file_search ADD CONSTRAINT rfs_state_shape CHECK (
            (preparation_status <> 'ready' OR (remote_store_name IS NOT NULL AND ready_at IS NOT NULL))
            AND (ready_at IS NULL OR remote_store_name IS NOT NULL)
            AND (cleaned_at IS NULL OR ready_at IS NULL OR cleaned_at >= ready_at)
            AND (cleanup_status = 'completed') = (cleaned_at IS NOT NULL)
            AND (preparation_status NOT IN ('paused','needs_review','failed') OR error_code IS NOT NULL))");

        DB::statement("ALTER TABLE run_file_search_documents ADD CONSTRAINT rfsd_status_valid CHECK (status IN ('pending','uploading','indexing','active','needs_review','failed','delete_pending','deleted') AND (provider_state IS NULL OR provider_state IN ('STATE_UNSPECIFIED','STATE_PENDING','STATE_ACTIVE','STATE_FAILED')))");
        DB::statement("ALTER TABLE run_file_search_documents ADD CONSTRAINT rfsd_identity_valid CHECK (
            (remote_document_name IS NULL OR (remote_store_name IS NOT NULL AND remote_document_name ~ ('^' || remote_store_name || '/documents/[a-z0-9-]{1,40}$')))
            AND (remote_operation_name IS NULL OR (remote_store_name IS NOT NULL AND remote_operation_name ~ ('^' || remote_store_name || '/(upload/)?operations/[a-zA-Z0-9_-]{1,128}$'))))");
        DB::statement("ALTER TABLE run_file_search_documents ADD CONSTRAINT rfsd_state_shape CHECK (
            (status <> 'indexing' OR remote_operation_name IS NOT NULL)
            AND (status <> 'active' OR (remote_document_name IS NOT NULL AND provider_state IS NOT NULL AND provider_state = 'STATE_ACTIVE' AND active_at IS NOT NULL))
            AND (status <> 'delete_pending' OR remote_document_name IS NOT NULL)
            AND (status = 'deleted') = (deleted_at IS NOT NULL)
            AND (deleted_at IS NULL OR remote_document_name IS NOT NULL)
            AND (active_at IS NULL OR remote_document_name IS NOT NULL)
            AND (deleted_at IS NULL OR active_at IS NULL OR deleted_at >= active_at)
            AND (status NOT IN ('needs_review','failed') OR error_code IS NOT NULL))");

        foreach (['run_file_search' => ['ready_at', 'cleaned_at'], 'run_file_search_documents' => ['active_at', 'deleted_at']] as $table => $dates) {
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_error_valid CHECK (error_code IS NULL OR error_code ~ '^[a-z][a-z0-9_]{0,63}$')");
            $dateChecks = array_map(fn (string $date): string => "({$date} IS NULL OR ({$date} >= created_at AND {$date} <= updated_at))", $dates);
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_dates_valid CHECK (updated_at >= created_at AND ".implode(' AND ', $dateChecks).')');
        }

        DB::statement("ALTER TABLE file_search_operations ADD CONSTRAINT fso_kind_valid CHECK (kind IN ('create_store','start_upload','finish_upload','get_store','get_operation','get_document','list_documents','list_stores','delete_document','delete_store'))");
        DB::statement("ALTER TABLE file_search_operations ADD CONSTRAINT fso_state_valid CHECK (state IN ('prepared','dispatched','awaiting_remote','confirmed','rejected','uncertain'))");
        DB::statement("ALTER TABLE file_search_operations ADD CONSTRAINT fso_shape_valid CHECK (
            ((state = 'prepared') = (intent_id IS NULL))
            AND (intent_id IS NULL OR intent_id < id)
            AND (state <> 'prepared' OR request_fingerprint IS NOT NULL)
            AND (state NOT IN ('rejected','uncertain') OR error_code IS NOT NULL)
            AND ((run_document_id IS NULL AND subject_key = 'store') OR (run_document_id IS NOT NULL AND subject_key = 'document:' || run_document_id::text))
            AND (kind NOT IN ('start_upload','finish_upload','get_operation','get_document','delete_document') OR run_document_id IS NOT NULL)
            AND (kind NOT IN ('create_store','get_store','list_stores','list_documents','delete_store') OR run_document_id IS NULL))");
        DB::statement("ALTER TABLE file_search_operations ADD CONSTRAINT fso_values_valid CHECK (
            (request_fingerprint IS NULL OR request_fingerprint ~ '^[0-9a-f]{64}$')
            AND (error_code IS NULL OR error_code ~ '^[a-z][a-z0-9_]{0,63}$')
            AND (http_status IS NULL OR http_status BETWEEN 100 AND 599)
            AND (reported_tokens IS NULL OR reported_tokens >= 0)
            AND (reserved_usd IS NULL OR reserved_usd >= 0)
            AND (estimated_usd IS NULL OR estimated_usd >= 0)
            AND (remote_resource_name IS NULL OR (remote_store_name IS NOT NULL AND (
                remote_resource_name = remote_store_name
                OR remote_resource_name ~ ('^' || remote_store_name || '/documents/[a-z0-9-]{1,40}$')
                OR remote_resource_name ~ ('^' || remote_store_name || '/(upload/)?operations/[a-zA-Z0-9_-]{1,128}$')))))");
        DB::statement("CREATE UNIQUE INDEX fso_one_terminal_result ON file_search_operations (intent_id) WHERE state IN ('confirmed','rejected')");
    }

    public function down(): void
    {
        Schema::dropIfExists('file_search_operations');
        Schema::dropIfExists('run_file_search_documents');
        Schema::dropIfExists('run_file_search');
        Schema::table('run_documents', fn (Blueprint $table) => $table->dropUnique('run_documents_id_run_unique'));
    }
};
