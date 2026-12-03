<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fms_activity', function (Blueprint $table): void {
            $table->index(['kind', 'event', 'created_at'], 'fms_admin_upload_timeline');
            $table->dropIndex('fms_admin_file_daily');
        });
        Schema::table('fms_renditions', fn (Blueprint $table) => $table->index(['state', 'created_at'], 'fms_rendition_queue_age'));
    }

    public function down(): void
    {
        Schema::table('fms_renditions', fn (Blueprint $table) => $table->dropIndex('fms_rendition_queue_age'));
        Schema::table('fms_activity', function (Blueprint $table): void {
            $table->index(['created_at', 'kind', 'event'], 'fms_admin_file_daily');
            $table->dropIndex('fms_admin_upload_timeline');
        });
    }
};
