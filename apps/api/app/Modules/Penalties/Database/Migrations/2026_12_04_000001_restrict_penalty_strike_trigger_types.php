<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'pgsql') {
            DB::statement(
                'ALTER TABLE penalty_strikes DROP CONSTRAINT IF EXISTS penalty_strikes_trigger_type_check'
            );
            DB::statement(
                "ALTER TABLE penalty_strikes
                 ADD CONSTRAINT penalty_strikes_trigger_type_check
                 CHECK (trigger_type IN ('ca_unsigned_overdue', 'liquidation_overdue', 'rmb_unsigned_overdue'))"
            );
        } elseif ($driver === 'mysql') {
            $exists = DB::selectOne(
                "SELECT CONSTRAINT_NAME
                 FROM information_schema.TABLE_CONSTRAINTS
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME = 'penalty_strikes'
                   AND CONSTRAINT_NAME = 'penalty_strikes_trigger_type_check'"
            );

            if ($exists) {
                DB::statement(
                    'ALTER TABLE penalty_strikes DROP CHECK penalty_strikes_trigger_type_check'
                );
            }

            DB::statement(
                "ALTER TABLE penalty_strikes
                 ADD CONSTRAINT penalty_strikes_trigger_type_check
                 CHECK (trigger_type IN ('ca_unsigned_overdue', 'liquidation_overdue', 'rmb_unsigned_overdue'))"
            );
        }
    }

    public function down(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'pgsql') {
            DB::statement(
                'ALTER TABLE penalty_strikes DROP CONSTRAINT IF EXISTS penalty_strikes_trigger_type_check'
            );
        } elseif ($driver === 'mysql') {
            $exists = DB::selectOne(
                "SELECT CONSTRAINT_NAME
                 FROM information_schema.TABLE_CONSTRAINTS
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME = 'penalty_strikes'
                   AND CONSTRAINT_NAME = 'penalty_strikes_trigger_type_check'"
            );

            if ($exists) {
                DB::statement(
                    'ALTER TABLE penalty_strikes DROP CHECK penalty_strikes_trigger_type_check'
                );
            }
        }
    }
};
