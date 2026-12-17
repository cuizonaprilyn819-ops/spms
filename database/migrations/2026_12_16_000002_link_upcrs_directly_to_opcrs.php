<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('upcrs', function (Blueprint $table) {
            $table->unsignedBigInteger('dpcr_id')->nullable()->change();
            $table->foreignId('opcr_id')->nullable()->constrained()->cascadeOnDelete();
            $table->unique(['opcr_id', 'employee_id']);
        });
    }

    public function down(): void
    {
        if (DB::table('upcrs')->whereNull('dpcr_id')->exists()) {
            throw new RuntimeException('Cannot roll back while directly linked UPCRs exist.');
        }

        Schema::table('upcrs', fn (Blueprint $table) => $table->dropUnique(['opcr_id', 'employee_id']));
        Schema::table('upcrs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('opcr_id');
            $table->unsignedBigInteger('dpcr_id')->nullable(false)->change();
        });
    }
};
