<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fms_archive_jobs', function (Blueprint $table): void {
            $table->timestamp('next_cleanup_at')->nullable();
            $table->index(['next_cleanup_at', 'expires_at', 'id'], 'fms_archive_cleanup_clock');
        });
        Schema::table('fms_upload_sessions', function (Blueprint $table): void {
            $table->timestamp('next_cleanup_at')->nullable();
            $table->index(['cleaned_at', 'next_cleanup_at', 'id'], 'fms_session_cleanup_clock');
        });
        if (! Schema::hasIndex('fms_entries', ['parent_id'])) {
            Schema::table('fms_entries', fn (Blueprint $table) => $table->index('parent_id', 'fms_maintenance_parent'));
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('fms_entries', 'fms_maintenance_parent')) {
            Schema::table('fms_entries', fn (Blueprint $table) => $table->dropIndex('fms_maintenance_parent'));
        }
        Schema::table('fms_upload_sessions', function (Blueprint $table): void {
            $table->dropIndex('fms_session_cleanup_clock');
            $table->dropColumn('next_cleanup_at');
        });
        Schema::table('fms_archive_jobs', function (Blueprint $table): void {
            $table->dropIndex('fms_archive_cleanup_clock');
            $table->dropColumn('next_cleanup_at');
        });
    }
};
