<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fms_governance_audit', function (Blueprint $table): void {
            $table->id();
            $table->ulid('workspace_public_id');
            $table->string('operation', 48);
            $table->string('actor_type', 64);
            $table->string('actor_id', 191);
            $table->string('subject_type', 32);
            $table->string('subject_id', 191);
            $table->json('changes');
            $table->timestamp('occurred_at');
            $table->index(['workspace_public_id', 'id'], 'fms_governance_workspace_cursor');
            $table->index(['workspace_public_id', 'operation', 'id'], 'fms_governance_operation_cursor');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fms_governance_audit');
    }
};
