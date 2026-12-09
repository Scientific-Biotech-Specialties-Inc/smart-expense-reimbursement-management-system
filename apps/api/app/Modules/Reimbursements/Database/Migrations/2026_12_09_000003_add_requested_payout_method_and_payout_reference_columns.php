<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('reimbursements')) {
            Schema::table('reimbursements', function (Blueprint $table) {
                if (!Schema::hasColumn('reimbursements', 'payout_method')) {
                    $table->string('payout_method', 60)->nullable();
                }
                if (!Schema::hasColumn('reimbursements', 'payout_method_other')) {
                    $table->string('payout_method_other', 255)->nullable();
                }
                if (!Schema::hasColumn('reimbursements', 'use_profile_default')) {
                    $table->boolean('use_profile_default')->default(false);
                }
            });
        }

        if (Schema::hasTable('payouts')) {
            Schema::table('payouts', function (Blueprint $table) {
                if (!Schema::hasColumn('payouts', 'reference_number')) {
                    $table->string('reference_number', 120)->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('reimbursements')) {
            $columns = array_values(array_filter([
                'use_profile_default',
                'payout_method_other',
                'payout_method',
            ], fn (string $col) => Schema::hasColumn('reimbursements', $col)));

            if (!empty($columns)) {
                Schema::table('reimbursements', function (Blueprint $table) use ($columns) {
                    $table->dropColumn($columns);
                });
            }
        }

        if (Schema::hasTable('payouts') && Schema::hasColumn('payouts', 'reference_number')) {
            Schema::table('payouts', function (Blueprint $table) {
                $table->dropColumn('reference_number');
            });
        }
    }
};
