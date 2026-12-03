<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fms_admin_hourly', function (Blueprint $table): void {
            $table->timestamp('hour')->primary();
            $table->unsignedBigInteger('managed_bytes');
            $table->unsignedBigInteger('failed_renditions');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fms_admin_hourly');
    }
};
