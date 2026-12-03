<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fms_entries', fn (Blueprint $table) => $table->index(['workspace_id', 'parent_id', 'trashed_at', 'id'], 'fms_archive_active_children'));
    }

    public function down(): void
    {
        Schema::table('fms_entries', fn (Blueprint $table) => $table->dropIndex('fms_archive_active_children'));
    }
};
