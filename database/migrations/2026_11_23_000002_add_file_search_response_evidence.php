<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('file_search_operations', fn (Blueprint $table) => $table->text('received_store_evidence')->nullable());
        DB::statement("ALTER TABLE file_search_operations ADD CONSTRAINT fso_received_evidence_valid CHECK (
            received_store_evidence IS NULL OR (intent_id IS NOT NULL AND state = 'uncertain'
                AND kind = 'create_store' AND octet_length(received_store_evidence) BETWEEN 1 AND 2048))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE file_search_operations DROP CONSTRAINT fso_received_evidence_valid');
        Schema::table('file_search_operations', fn (Blueprint $table) => $table->dropColumn('received_store_evidence'));
    }
};
