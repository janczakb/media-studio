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
        if (! Schema::hasColumn('fms_memberships', 'principal_key')) {
            Schema::table('fms_memberships', function (Blueprint $table): void {
                $table->char('principal_key', 64)->nullable();
            });
        }
        $table = DB::connection()->getQueryGrammar()->wrapTable('fms_memberships');
        DB::table('fms_memberships')->whereNull('principal_key')
            ->select(['id', 'principal_type', 'principal_id'])->chunkById(250, function ($rows) use ($table): void {
                $ids = $rows->pluck('id')->all();
                $cases = implode(' ', array_fill(0, count($ids), 'WHEN ? THEN ?'));
                $in = implode(', ', array_fill(0, count($ids), '?'));
                $bindings = [];
                foreach ($rows as $row) {
                    $bindings[] = $row->id;
                    $bindings[] = hash('sha256', json_encode([$row->principal_type, $row->principal_id], JSON_THROW_ON_ERROR));
                }
                DB::update("UPDATE {$table} SET principal_key = CASE id {$cases} ELSE principal_key END
                    WHERE principal_key IS NULL AND id IN ({$in})", [...$bindings, ...$ids]);
            });
        $this->withWorkspaceForeignKeyIndex(function (): void {
            Schema::table('fms_memberships', function (Blueprint $table): void {
                $table->dropUnique('fms_member_identity');
                $table->dropIndex('fms_member_workspaces');
                $table->unique(['workspace_id', 'principal_key'], 'fms_member_identity');
                $table->index(['principal_key', 'workspace_id'], 'fms_member_workspaces');
            });
        });
        Schema::table('fms_entries', function (Blueprint $table): void {
            $table->unsignedInteger('revision')->default(1);
            $table->json('metadata')->nullable();
            $table->timestamp('trashed_at')->nullable();
            $table->index(['workspace_id', 'trashed_at', 'parent_scope', 'sort_group', 'normalized_name', 'id'], 'fms_active_browse');
            $table->index(['workspace_id', 'media_type', 'trashed_at', 'sort_group', 'normalized_name', 'id'], 'fms_active_photos');
        });
    }

    public function down(): void
    {
        Schema::table('fms_entries', function (Blueprint $table): void {
            $table->dropIndex('fms_active_browse');
            $table->dropIndex('fms_active_photos');
            $table->dropColumn(['revision', 'metadata', 'trashed_at']);
        });
        $this->withWorkspaceForeignKeyIndex(function (): void {
            Schema::table('fms_memberships', function (Blueprint $table): void {
                $table->dropUnique('fms_member_identity');
                $table->dropIndex('fms_member_workspaces');
                $table->dropColumn('principal_key');
                $table->unique(['workspace_id', 'principal_type', 'principal_id'], 'fms_member_identity');
                $table->index(['principal_type', 'principal_id', 'workspace_id'], 'fms_member_workspaces');
            });
        });
    }

    private function withWorkspaceForeignKeyIndex(Closure $replace): void
    {
        $needsTemporaryIndex = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
        if ($needsTemporaryIndex && ! Schema::hasIndex('fms_memberships', 'fms_member_workspace_migration')) {
            Schema::table('fms_memberships', fn (Blueprint $table) => $table->index('workspace_id', 'fms_member_workspace_migration'));
        }

        $replace();

        if ($needsTemporaryIndex) {
            Schema::table('fms_memberships', fn (Blueprint $table) => $table->dropIndex('fms_member_workspace_migration'));
        }
    }
};
