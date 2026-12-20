<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('period_pcr_archives', function (Blueprint $t) {
            $t->id();
            $t->foreignId('evaluation_cycle_id')->constrained()->restrictOnDelete();
            $t->string('type', 4);
            $t->unsignedBigInteger('report_id');
            $t->unsignedBigInteger('owner_id')->nullable()->index();
            $t->unsignedBigInteger('prepared_by')->nullable()->index();
            $t->unsignedBigInteger('reviewer_id')->nullable()->index();
            $t->unsignedBigInteger('approved_by')->nullable()->index();
            $t->timestamp('archived_at')->index();
            $t->char('digest', 64);
            $t->json('summary');
            $t->json('snapshot');
            $t->unique(['evaluation_cycle_id', 'type', 'report_id', 'digest'], 'period_report_copy_unique');
        });

        Schema::create('period_target_balances', function (Blueprint $t) {
            $t->id();
            $t->foreignId('evaluation_cycle_id')->constrained()->restrictOnDelete();
            $t->foreignId('next_cycle_id')->nullable()->constrained('evaluation_cycles')->restrictOnDelete();
            $t->string('source_key', 100);
            $t->unsignedBigInteger('office_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->foreignId('draft_id')->nullable()->unique()->constrained('target_document_drafts')->restrictOnDelete();
            $t->json('details');
            $t->timestamps();
            $t->unique(['evaluation_cycle_id', 'source_key']);
            $t->index(['next_cycle_id', 'user_id']);
            $t->index(['next_cycle_id', 'office_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('period_target_balances');
        Schema::dropIfExists('period_pcr_archives');
    }
};
