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
            $table->index(['actor_id', 'id'], 'fms_admin_file_actor');
            $table->index(['workspace_id', 'id'], 'fms_admin_file_workspace');
            $table->index(['created_at', 'kind', 'event'], 'fms_admin_file_daily');
        });
        Schema::table('fms_governance_audit', fn (Blueprint $table) => $table->index(['actor_id', 'id'], 'fms_admin_governance_actor'));
        Schema::table('fms_renditions', fn (Blueprint $table) => $table->index(['state', 'id'], 'fms_admin_rendition_state'));
    }

    public function down(): void
    {
        Schema::table('fms_activity', function (Blueprint $table): void {
            $table->dropIndex('fms_admin_file_actor');
            $table->dropIndex('fms_admin_file_workspace');
            $table->dropIndex('fms_admin_file_daily');
        });
        Schema::table('fms_governance_audit', fn (Blueprint $table) => $table->dropIndex('fms_admin_governance_actor'));
        Schema::table('fms_renditions', fn (Blueprint $table) => $table->dropIndex('fms_admin_rendition_state'));
    }
};
