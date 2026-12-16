<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('evaluations', function (Blueprint $table) {
            $table->unsignedBigInteger('performance_target_id')->nullable()->change();
            $table->foreignId('ipcr_id')->nullable()->unique()->constrained()->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('evaluations')->whereNotNull('ipcr_id')->exists()) {
            throw new \RuntimeException('Cannot roll back while assigned IPCR evaluations exist.');
        }
        Schema::table('evaluations', function (Blueprint $table) {
            $table->dropUnique(['ipcr_id']);
        });
        Schema::table('evaluations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('ipcr_id');
            $table->unsignedBigInteger('performance_target_id')->nullable(false)->change();
        });
    }
};
