<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('commitment_plans', function (Blueprint $table) {
            $table->string('approval_method')->nullable();
            $table->foreignId('assignment_approved_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('commitment_plans', function (Blueprint $table) {
            $table->dropConstrainedForeignId('assignment_approved_by');
            $table->dropColumn('approval_method');
        });
    }
};
