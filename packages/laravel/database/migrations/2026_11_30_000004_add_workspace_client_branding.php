<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fms_workspaces', function (Blueprint $table): void {
            $table->string('portal_name', 100)->nullable();
            $table->string('portal_intro', 500)->nullable();
            $table->string('portal_accent', 7)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('fms_workspaces', fn (Blueprint $table) => $table->dropColumn(['portal_name', 'portal_intro', 'portal_accent']));
    }
};
