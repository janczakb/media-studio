<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fms_asset_rights', function (Blueprint $table): void {
            $table->foreignId('entry_id')->primary()->constrained('fms_entries')->cascadeOnDelete();
            $table->string('license', 500)->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->boolean('legal_hold')->default(false);
            $table->index(['legal_hold', 'entry_id'], 'fms_asset_rights_holds');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fms_asset_rights');
    }
};
