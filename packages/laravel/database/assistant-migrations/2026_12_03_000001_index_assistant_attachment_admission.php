<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fms_ai_attachments', function (Blueprint $table): void {
            $table->index(['workspace_id', 'principal_key', 'run_id', 'expires_at', 'bytes'], 'fms_ai_pending_attachment_bytes');
        });
    }

    public function down(): void
    {
        Schema::table('fms_ai_attachments', fn (Blueprint $table) => $table->dropIndex('fms_ai_pending_attachment_bytes'));
    }
};
