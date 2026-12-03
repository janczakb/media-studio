<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fms_content_jobs', fn (Blueprint $table) => $table->index(['state', 'entry_id'], 'fms_content_pending_entries'));
    }

    public function down(): void
    {
        Schema::table('fms_content_jobs', fn (Blueprint $table) => $table->dropIndex('fms_content_pending_entries'));
    }
};
