<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fms_workspace_groups', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained('fms_workspaces')->cascadeOnDelete();
            $table->ulid('public_id')->unique();
            $table->string('name', 100);
            $table->string('normalized_name', 100);
            $table->string('role', 12);
            $table->unsignedInteger('revision')->default(1);
            $table->timestamps();
            $table->unique(['workspace_id', 'normalized_name'], 'fms_workspace_group_name');
        });
        Schema::create('fms_workspace_group_members', function (Blueprint $table): void {
            $table->foreignId('group_id')->constrained('fms_workspace_groups')->cascadeOnDelete();
            $table->char('principal_key', 64);
            $table->string('principal_type', 64);
            $table->string('principal_id', 191);
            $table->primary(['group_id', 'principal_key'], 'fms_workspace_group_member');
            $table->index(['principal_key', 'group_id'], 'fms_workspace_group_principal');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fms_workspace_group_members');
        Schema::dropIfExists('fms_workspace_groups');
    }
};
