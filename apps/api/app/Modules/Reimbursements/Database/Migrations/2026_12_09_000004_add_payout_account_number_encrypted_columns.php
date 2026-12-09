<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add encrypted payout account number storage to reimbursements and cash_advances.
     */
    public function up(): void
    {
        if (Schema::hasTable('reimbursements') && ! Schema::hasColumn('reimbursements', 'payout_account_number_encrypted')) {
            Schema::table('reimbursements', function (Blueprint $table) {
                $table->text('payout_account_number_encrypted')->nullable()->after('payout_account_last4');
            });
        }

        if (Schema::hasTable('cash_advances') && ! Schema::hasColumn('cash_advances', 'payout_account_number_encrypted')) {
            Schema::table('cash_advances', function (Blueprint $table) {
                $table->text('payout_account_number_encrypted')->nullable()->after('payout_account_last4');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('reimbursements') && Schema::hasColumn('reimbursements', 'payout_account_number_encrypted')) {
            Schema::table('reimbursements', function (Blueprint $table) {
                $table->dropColumn('payout_account_number_encrypted');
            });
        }

        if (Schema::hasTable('cash_advances') && Schema::hasColumn('cash_advances', 'payout_account_number_encrypted')) {
            Schema::table('cash_advances', function (Blueprint $table) {
                $table->dropColumn('payout_account_number_encrypted');
            });
        }
    }
};
