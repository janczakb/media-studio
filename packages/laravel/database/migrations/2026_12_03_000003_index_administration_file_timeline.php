<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fms_activity', fn (Blueprint $table) => $table->index(['created_at', 'id'], 'fms_admin_file_timeline'));
    }

    public function down(): void
    {
        Schema::table('fms_activity', fn (Blueprint $table) => $table->dropIndex('fms_admin_file_timeline'));
    }
};
