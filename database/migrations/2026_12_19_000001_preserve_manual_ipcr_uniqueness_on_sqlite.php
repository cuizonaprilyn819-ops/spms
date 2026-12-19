<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // SQLite table rebuilds can lose the WHERE clause of a partial index.
        // Only manual IPCRs are unique per UPCR and employee. Target IPCRs keep
        // their separate office_target_id / employee_id constraint.
        if (DB::getDriverName() !== 'sqlite') return;

        DB::transaction(function () {
            DB::statement('DROP INDEX IF EXISTS ipcrs_manual_upcr_employee_unique');
            DB::statement('CREATE UNIQUE INDEX ipcrs_manual_upcr_employee_unique ON ipcrs (upcr_id, employee_id) WHERE office_target_id IS NULL');
        });
    }

    public function down(): void
    {
        // Preserve the original partial index from the hierarchy migration.
    }
};
