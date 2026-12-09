<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (config('database.default') === 'sqlite') {
            return;
        }

        DB::statement("ALTER TABLE cash_advances MODIFY COLUMN status ENUM('pending', 'approved', 'rejected', 'disbursed', 'signed', 'liquidated', 'overdue', 'settled', 'under-review', 'incomplete', 'disputed') NOT NULL DEFAULT 'pending'");
    }

    public function down(): void
    {
        if (config('database.default') === 'sqlite') {
            return;
        }

        DB::statement("ALTER TABLE cash_advances MODIFY COLUMN status ENUM('pending', 'approved', 'rejected', 'disbursed', 'signed', 'liquidated', 'overdue', 'settled', 'under-review', 'incomplete') NOT NULL DEFAULT 'pending'");
    }
};
