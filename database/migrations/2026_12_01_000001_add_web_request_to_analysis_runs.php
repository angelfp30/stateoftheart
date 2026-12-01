<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('analysis_runs', function (Blueprint $table) {
            $table->timestampTz('web_requested_at', 6)->nullable();
            $table->char('web_authorization_sha256', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('analysis_runs', fn (Blueprint $table) => $table->dropColumn(['web_requested_at', 'web_authorization_sha256']));
    }
};
