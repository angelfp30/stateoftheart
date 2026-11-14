<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('projects', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete()->restrictOnUpdate();
            $table->string('title');
            $table->text('research_topic')->nullable();
            $table->string('status', 32)->default('draft');
            $table->timestamps();
            $table->index(['user_id', 'created_at']);
        });
        DB::statement("ALTER TABLE projects ADD CONSTRAINT projects_title_nonblank CHECK (title ~ '[^[:space:]]')");
        DB::statement("ALTER TABLE projects ADD CONSTRAINT projects_status_allowed CHECK (status IN ('draft', 'deleting', 'deletion_failed'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('projects');
    }
};
