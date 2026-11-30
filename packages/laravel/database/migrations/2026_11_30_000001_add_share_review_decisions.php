<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fms_shares', function (Blueprint $table): void {
            $table->ulid('pinned_version_id')->nullable()->index();
            $table->string('review_decision', 24)->nullable();
            $table->timestamp('review_decided_at')->nullable();
            $table->ulid('review_publication_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('fms_shares', function (Blueprint $table): void {
            $table->dropIndex(['pinned_version_id']);
            $table->dropColumn(['pinned_version_id', 'review_decision', 'review_decided_at', 'review_publication_id']);
        });
    }
};
