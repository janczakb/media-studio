<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fms_renditions', fn (Blueprint $table) => $table->index(['state', 'id'], 'fms_rendition_state_cursor'));
    }

    public function down(): void
    {
        Schema::table('fms_renditions', fn (Blueprint $table) => $table->dropIndex('fms_rendition_state_cursor'));
    }
};
