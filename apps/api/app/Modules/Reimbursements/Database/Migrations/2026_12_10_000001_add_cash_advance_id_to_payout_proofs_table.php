<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (!Schema::hasTable('payout_proofs') || Schema::hasColumn('payout_proofs', 'cash_advance_id')) {
            return;
        }

        Schema::table('payout_proofs', function (Blueprint $table) {
            $table->unsignedBigInteger('cash_advance_id')->nullable()->after('reimbursement_id');
            $table->index('cash_advance_id', 'payout_proofs_cash_advance_idx');
            $table->foreign('cash_advance_id')
                ->references('id')
                ->on('cash_advances')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('payout_proofs') || !Schema::hasColumn('payout_proofs', 'cash_advance_id')) {
            return;
        }

        Schema::table('payout_proofs', function (Blueprint $table) {
            $table->dropForeign(['cash_advance_id']);
            $table->dropIndex('payout_proofs_cash_advance_idx');
            $table->dropColumn('cash_advance_id');
        });
    }
};
