<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fms_share_guest_comments', function (Blueprint $table): void {
            $table->foreignId('entry_id')->nullable()->constrained('fms_entries')->cascadeOnDelete();
            $table->index(['share_id', 'entry_id', 'id'], 'fms_guest_comments_file_index');
        });
    }

    public function down(): void
    {
        Schema::table('fms_share_guest_comments', function (Blueprint $table): void {
            $table->dropIndex('fms_guest_comments_file_index');
            $table->dropConstrainedForeignId('entry_id');
        });
    }
};
