<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fms_admin_workspace_limits', function (Blueprint $table): void {
            $table->foreignId('workspace_id')->primary()->constrained('fms_workspaces')->cascadeOnDelete();
            $table->unsignedBigInteger('limit_bytes');
            $table->unsignedTinyInteger('warning_percent');
        });
        Schema::table('fms_entries', function (Blueprint $table): void {
            $table->index(['workspace_id', 'source_kind', 'kind', 'trashed_at', 'size_bytes'], 'fms_admin_managed_capacity');
        });
        Schema::create('fms_admin_rendition_batches', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignId('workspace_id')->constrained('fms_workspaces')->cascadeOnDelete();
            $table->uuid('request_id');
            $table->string('actor_type', 64);
            $table->string('actor_id', 191);
            $table->string('state', 16);
            $table->json('entries');
            $table->json('wave');
            $table->unsignedSmallInteger('processed')->default(0);
            $table->unsignedSmallInteger('completed')->default(0);
            $table->unsignedSmallInteger('failed')->default(0);
            $table->unsignedSmallInteger('skipped')->default(0);
            $table->timestamps();
            $table->unique(['workspace_id', 'request_id']);
            $table->index(['state', 'updated_at', 'id']);
        });
        Schema::create('fms_admin_storage_checks', function (Blueprint $table): void {
            $table->foreignId('workspace_id')->primary()->constrained('fms_workspaces')->cascadeOnDelete();
            $table->char('scope_hash', 64);
            $table->json('progress');
            $table->timestamp('updated_at');
        });
        Schema::create('fms_admin_daily', function (Blueprint $table): void {
            $table->date('day')->primary();
            $table->unsignedBigInteger('managed_bytes');
            $table->unsignedBigInteger('failed_renditions');
            $table->timestamp('updated_at');
        });
        Schema::create('fms_admin_ai_daily', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained('fms_workspaces')->cascadeOnDelete();
            $table->date('day');
            $table->string('operation', 24);
            $table->string('provider', 80);
            $table->string('model', 160);
            $table->unsignedBigInteger('started')->default(0);
            $table->unsignedBigInteger('completed')->default(0);
            $table->unsignedBigInteger('failed')->default(0);
            $table->unsignedBigInteger('elapsed_ms')->default(0);
            $table->unsignedBigInteger('input_tokens')->default(0);
            $table->unsignedBigInteger('output_tokens')->default(0);
            $table->unsignedBigInteger('measured')->default(0);
            $table->unique(['workspace_id', 'day', 'operation', 'provider', 'model'], 'fms_admin_ai_daily_unique');
            $table->index(['day', 'id']);
        });
    }

    public function down(): void
    {
        Schema::table('fms_entries', fn (Blueprint $table) => $table->dropIndex('fms_admin_managed_capacity'));
        Schema::dropIfExists('fms_admin_workspace_limits');
        Schema::dropIfExists('fms_admin_rendition_batches');
        Schema::dropIfExists('fms_admin_ai_daily');
        Schema::dropIfExists('fms_admin_daily');
        Schema::dropIfExists('fms_admin_storage_checks');
    }
};
