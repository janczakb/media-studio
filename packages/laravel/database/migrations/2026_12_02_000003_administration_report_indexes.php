<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fms_governance_audit', function (Blueprint $table): void {
            $table->index(['workspace_public_id', 'operation', 'subject_id', 'id'], 'fms_admin_job_history');
            $table->index(['occurred_at', 'id'], 'fms_admin_governance_timeline');
        });
        Schema::table('fms_workspaces', fn (Blueprint $table) => $table->index(['disk', 'id'], 'fms_admin_disk_workspaces'));
    }

    public function down(): void
    {
        Schema::table('fms_governance_audit', function (Blueprint $table): void {
            $table->dropIndex('fms_admin_job_history');
            $table->dropIndex('fms_admin_governance_timeline');
        });
        Schema::table('fms_workspaces', fn (Blueprint $table) => $table->dropIndex('fms_admin_disk_workspaces'));
    }
};
