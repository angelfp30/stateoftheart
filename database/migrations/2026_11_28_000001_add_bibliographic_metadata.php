<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documents', fn (Blueprint $table) => $table->jsonb('bibliographic_metadata')->nullable());
        Schema::table('run_documents', fn (Blueprint $table) => $table->jsonb('bibliographic_metadata_snapshot')->nullable());
        foreach (['documents' => 'bibliographic_metadata', 'run_documents' => 'bibliographic_metadata_snapshot'] as $table => $column) {
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_bibliography_object CHECK ({$column} IS NULL OR jsonb_typeof({$column}) = 'object')");
        }
    }

    public function down(): void
    {
        Schema::table('run_documents', fn (Blueprint $table) => $table->dropColumn('bibliographic_metadata_snapshot'));
        Schema::table('documents', fn (Blueprint $table) => $table->dropColumn('bibliographic_metadata'));
    }
};
