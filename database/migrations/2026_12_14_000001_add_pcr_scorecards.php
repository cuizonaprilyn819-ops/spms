<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pcr_scorecards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('commitment_plan_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('revision');
            $table->unique(['commitment_plan_id', 'revision']);
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('commitment_approver_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('assessor_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('reviewer_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('approver_id')->constrained('users')->restrictOnDelete();
            $table->json('layout');
            $table->json('assessment')->nullable();
            $table->json('decisions');
            $table->timestamp('reviewed_at')->nullable();
            $table->string('stage', 20)->default('preparation');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        if (DB::table('pcr_scorecards')->exists()) {
            throw new RuntimeException('Retain the signed and draft performance records.');
        }
        Schema::dropIfExists('pcr_scorecards');
    }
};
