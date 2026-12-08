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
                if (!Schema::hasColumn('reimbursements', 'penalty_deduction_amount')) {
                    $table->decimal('penalty_deduction_amount', 15, 2)->default(0)->after('amount');
                }
                if (!Schema::hasColumn('reimbursements', 'net_payout_amount')) {
                    $table->decimal('net_payout_amount', 15, 2)->nullable()->after('penalty_deduction_amount');
                }
            });
        }

        if (Schema::hasTable('payouts')) {
            Schema::table('payouts', function (Blueprint $table) {
                if (!Schema::hasColumn('payouts', 'gross_amount')) {
                    $table->decimal('gross_amount', 15, 2)->nullable()->after('amount');
                }
                if (!Schema::hasColumn('payouts', 'penalty_deduction_amount')) {
                    $table->decimal('penalty_deduction_amount', 15, 2)->default(0)->after('gross_amount');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('payouts')) {
            Schema::table('payouts', function (Blueprint $table) {
                if (Schema::hasColumn('payouts', 'penalty_deduction_amount')) {
                    $table->dropColumn('penalty_deduction_amount');
                }
                if (Schema::hasColumn('payouts', 'gross_amount')) {
                    $table->dropColumn('gross_amount');
                }
            });
        }

        if (Schema::hasTable('reimbursements')) {
            Schema::table('reimbursements', function (Blueprint $table) {
                if (Schema::hasColumn('reimbursements', 'net_payout_amount')) {
                    $table->dropColumn('net_payout_amount');
                }
                if (Schema::hasColumn('reimbursements', 'penalty_deduction_amount')) {
                    $table->dropColumn('penalty_deduction_amount');
                }
            });
        }
    }
};
