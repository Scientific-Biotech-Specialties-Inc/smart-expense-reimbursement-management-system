<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('penalty_strikes')) {
            // Transition any legacy active liquidation_overdue strikes before tightening constraints.
            DB::table('penalty_strikes')
                ->where('trigger_type', 'liquidation_overdue')
                ->where('status', 'active')
                ->update([
                    'status' => 'reset',
                    'resolved_by_id' => null,
                    'resolved_at' => now(),
                    'resolution_note' => 'Automatically cleared: overdue liquidations are governed by daily monetary penalties only.',
                    'updated_at' => now(),
                ]);

            if (Schema::hasColumn('penalty_strikes', 'appeal_id')) {
                Schema::table('penalty_strikes', function (Blueprint $table) {
                    $table->dropForeign(['appeal_id']);
                    $table->dropColumn('appeal_id');
                });
            }

            $driver = DB::getDriverName();
            if ($driver === 'pgsql') {
                DB::statement(
                    'ALTER TABLE penalty_strikes DROP CONSTRAINT IF EXISTS penalty_strikes_trigger_type_check'
                );
                // NOT VALID preserves any historical resolved liquidation_overdue rows while blocking future invalid writes.
                DB::statement(
                    "ALTER TABLE penalty_strikes
                     ADD CONSTRAINT penalty_strikes_trigger_type_check
                     CHECK (trigger_type IN ('ca_unsigned_overdue', 'rmb_unsigned_overdue')) NOT VALID"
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

                // Only add strict CHECK on MySQL if no legacy liquidation_overdue rows remain.
                $hasLegacy = DB::table('penalty_strikes')
                    ->whereNotIn('trigger_type', ['ca_unsigned_overdue', 'rmb_unsigned_overdue'])
                    ->exists();
                if (!$hasLegacy) {
                    DB::statement(
                        "ALTER TABLE penalty_strikes
                         ADD CONSTRAINT penalty_strikes_trigger_type_check
                         CHECK (trigger_type IN ('ca_unsigned_overdue', 'rmb_unsigned_overdue'))"
                    );
                }
            }
        }

        Schema::dropIfExists('penalty_appeals');
    }

    public function down(): void
    {
        if (!Schema::hasTable('penalty_appeals')) {
            Schema::create('penalty_appeals', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->unsignedInteger('cycle_number')->default(1);
                $table->text('explanation');
                $table->string('letter_file_path');
                $table->string('letter_file_name');
                $table->string('letter_mime_type', 100)->nullable();
                $table->string('letter_file_hash', 64);
                $table->string('status', 20)->default('pending');
                $table->foreignId('reviewed_by_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('reviewed_by_name')->nullable();
                $table->timestamp('reviewed_at')->nullable();
                $table->text('admin_comment')->nullable();
                $table->timestamps();

                $table->index(['user_id', 'cycle_number', 'status'], 'penalty_appeals_user_cycle_status_idx');
            });
        }

        if (Schema::hasTable('penalty_strikes') && !Schema::hasColumn('penalty_strikes', 'appeal_id')) {
            Schema::table('penalty_strikes', function (Blueprint $table) {
                $table->foreignId('appeal_id')->nullable()->after('issued_by_name')->constrained('penalty_appeals')->nullOnDelete();
            });
        }
    }
};
