<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('target_documents', function (Blueprint $table) {
            // Unscoped uploads stay private, including all pre-existing records.
            $table->foreignId('workspace_office_id')->nullable()->constrained('offices')->restrictOnDelete();
            $table->unique(['workspace_office_id', 'evaluation_cycle_id', 'content_hash'], 'opcr_workspace_file_unique');
        });
    }

    public function down(): void
    {
        Schema::table('target_documents', function (Blueprint $table) {
            $table->dropUnique('opcr_workspace_file_unique');
            $table->dropConstrainedForeignId('workspace_office_id');
        });
    }
};
