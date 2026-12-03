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
            $table->index(['expires_at', 'id'], 'fms_archive_expiry_cursor');
            $table->index(['state', 'updated_at', 'id'], 'fms_archive_recovery_clock');
        });
    }

    public function down(): void
    {
        Schema::table('fms_archive_jobs', function (Blueprint $table): void {
            $table->dropIndex('fms_archive_expiry_cursor');
            $table->dropIndex('fms_archive_recovery_clock');
        });
    }
};
