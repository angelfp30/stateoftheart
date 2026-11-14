<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('documents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->constrained()->restrictOnDelete()->restrictOnUpdate();
            $table->string('original_name');
            $table->string('storage_disk', 32)->default('documents');
            $table->string('private_path', 1024);
            $table->string('sha256', 64);
            $table->string('mime', 127);
            $table->bigInteger('size');
            $table->string('status', 32)->default('uploading');
            $table->string('error_code', 64)->nullable();
            $table->string('pdf_structure_status', 32)->default('not_checked');
            $table->string('text_diagnostic', 32)->default('not_checked');
            $table->string('diagnostic_code', 64)->nullable();
            $table->string('local_parser_version', 32)->nullable();
            $table->timestampTz('local_inspected_at')->nullable();
            $table->uuid('upload_token')->nullable();
            $table->timestampTz('upload_expires_at')->nullable();
            $table->timestamps();
            $table->unique(['project_id', 'sha256']);
            $table->unique(['storage_disk', 'private_path']);
            $table->index(['project_id', 'status']);
        });
        DB::statement('ALTER TABLE documents ADD CONSTRAINT documents_size_positive CHECK (size > 0)');
        DB::statement("ALTER TABLE documents ADD CONSTRAINT documents_sha256_format CHECK (sha256 ~ '^[0-9a-f]{64}$')");
        DB::statement("ALTER TABLE documents ADD CONSTRAINT documents_status_allowed CHECK (status IN ('uploading', 'stored', 'upload_failed', 'deleting', 'deletion_failed'))");
        DB::statement("ALTER TABLE documents ADD CONSTRAINT documents_structure_allowed CHECK (pdf_structure_status IN ('not_checked', 'valid_by_local_parser', 'invalid', 'inconclusive'))");
        DB::statement("ALTER TABLE documents ADD CONSTRAINT documents_text_allowed CHECK (text_diagnostic IN ('not_checked', 'recovered', 'not_recovered', 'error'))");
        DB::statement("ALTER TABLE documents ADD CONSTRAINT documents_storage_nonblank CHECK (original_name ~ '[^[:space:]]' AND storage_disk ~ '[^[:space:]]' AND private_path ~ '[^[:space:]]' AND mime ~ '[^[:space:]]')");
        DB::statement("ALTER TABLE documents ADD CONSTRAINT documents_upload_reservation CHECK ((status = 'uploading' AND upload_token IS NOT NULL AND upload_expires_at IS NOT NULL) OR (status <> 'uploading' AND upload_token IS NULL AND upload_expires_at IS NULL))");
    }

    public function down(): void
    {
        Schema::dropIfExists('documents');
    }
};
