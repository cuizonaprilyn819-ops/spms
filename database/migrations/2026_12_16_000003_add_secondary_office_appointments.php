<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('secondary_office_appointments', function (Blueprint $table) {
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('office_id')->constrained()->restrictOnDelete();
            $table->foreignId('role_id')->constrained()->restrictOnDelete();
        });
        Schema::table('ipcrs', fn (Blueprint $table) => $table->foreignId('office_id')->nullable()->constrained()->restrictOnDelete());
        foreach (['dpcrs' => ['opcr_id'], 'upcrs' => ['dpcr_id', 'opcr_id']] as $name => $links) {
            foreach ($links as $link) {
                Schema::table($name, fn (Blueprint $table) => $table->unique([$link, 'employee_id', 'office_id']));
                Schema::table($name, fn (Blueprint $table) => $table->dropUnique([$link, 'employee_id']));
            }
        }
    }

    public function down(): void
    {
        foreach (['dpcrs' => ['opcr_id'], 'upcrs' => ['dpcr_id', 'opcr_id']] as $name => $links) {
            foreach ($links as $link) {
                Schema::table($name, fn (Blueprint $table) => $table->unique([$link, 'employee_id']));
                Schema::table($name, fn (Blueprint $table) => $table->dropUnique([$link, 'employee_id', 'office_id']));
            }
        }
        Schema::table('ipcrs', fn (Blueprint $table) => $table->dropConstrainedForeignId('office_id'));
        Schema::dropIfExists('secondary_office_appointments');
    }
};
