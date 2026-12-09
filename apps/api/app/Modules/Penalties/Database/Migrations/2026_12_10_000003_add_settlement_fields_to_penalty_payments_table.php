<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('penalty_payments')) {
            return;
        }

        Schema::table('penalty_payments', function (Blueprint $table) {
            if (!Schema::hasColumn('penalty_payments', 'penalty_settlement_id')) {
                $table->unsignedBigInteger('penalty_settlement_id')->nullable()->after('reimbursement_id');
                $table->index('penalty_settlement_id', 'penalty_payments_settlement_idx');
            }
            if (!Schema::hasColumn('penalty_payments', 'reference_number')) {
                $table->string('reference_number', 100)->nullable()->after('payment_method');
            }
            if (!Schema::hasColumn('penalty_payments', 'payment_date')) {
                $table->date('payment_date')->nullable()->after('reference_number');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('penalty_payments')) {
            return;
        }

        Schema::table('penalty_payments', function (Blueprint $table) {
            if (Schema::hasColumn('penalty_payments', 'penalty_settlement_id')) {
                $table->dropIndex('penalty_payments_settlement_idx');
                $table->dropColumn('penalty_settlement_id');
            }
            if (Schema::hasColumn('penalty_payments', 'reference_number')) {
                $table->dropColumn('reference_number');
            }
            if (Schema::hasColumn('penalty_payments', 'payment_date')) {
                $table->dropColumn('payment_date');
            }
        });
    }
};
