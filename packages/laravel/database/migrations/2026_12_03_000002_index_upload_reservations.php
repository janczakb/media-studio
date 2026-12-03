<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $generated = in_array(DB::getDriverName(), ['sqlite', 'mysql', 'mariadb'], true) ? 'virtualAs' : 'storedAs';
        Schema::table('fms_upload_sessions', function (Blueprint $table) use ($generated, $sqlite): void {
            $table->index(['workspace_id', 'cleaned_at', 'state', 'expires_at', 'size_bytes'], 'fms_session_active_bytes');
            if (! $sqlite) {
                $table->boolean('remote_upload_open')->{$generated}("transport = 's3-multipart' AND provider_upload_id IS NOT NULL");
                $table->index(['workspace_id', 'cleaned_at', 'remote_upload_open', 'state', 'expires_at', 'size_bytes'], 'fms_session_remote_cleanup');
            }
            $table->dropIndex('fms_session_reserved');
        });
        if ($sqlite) {
            $grammar = DB::connection()->getQueryGrammar();
            $index = $grammar->wrap('fms_session_remote_cleanup');
            $table = $grammar->wrapTable('fms_upload_sessions');
            DB::statement("CREATE INDEX {$index} ON {$table} (workspace_id, state, expires_at, size_bytes)
                WHERE cleaned_at IS NULL AND transport = 's3-multipart' AND provider_upload_id IS NOT NULL");
        }
    }

    public function down(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        Schema::table('fms_upload_sessions', function (Blueprint $table) use ($sqlite): void {
            $table->index(['workspace_id', 'cleaned_at'], 'fms_session_reserved');
            $table->dropIndex('fms_session_active_bytes');
            $table->dropIndex('fms_session_remote_cleanup');
            if (! $sqlite) {
                $table->dropColumn('remote_upload_open');
            }
        });
    }
};
