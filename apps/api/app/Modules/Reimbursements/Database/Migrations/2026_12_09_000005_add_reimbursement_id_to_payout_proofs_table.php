<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (!Schema::hasTable('payout_proofs')) {
            return;
        }

        if (!Schema::hasColumn('payout_proofs', 'reimbursement_id')) {
            Schema::table('payout_proofs', function (Blueprint $table) {
                $table->unsignedBigInteger('reimbursement_id')->nullable()->after('id');
                $table->index('reimbursement_id', 'payout_proofs_reimbursement_idx');
                $table->foreign('reimbursement_id')
                    ->references('id')
                    ->on('reimbursements')
                    ->cascadeOnDelete();
            });
        }

        if (Schema::hasColumn('payout_proofs', 'payout_id')) {
            $hasPayoutFk = collect(Schema::getForeignKeys('payout_proofs'))
                ->contains(fn (array $fk) => ($fk['columns'] ?? []) === ['payout_id']);

            Schema::table('payout_proofs', function (Blueprint $table) use ($hasPayoutFk) {
                if ($hasPayoutFk) {
                    $table->dropForeign(['payout_id']);
                }
                $table->unsignedBigInteger('payout_id')->nullable()->change();
                $table->foreign('payout_id')
                    ->references('id')
                    ->on('payouts')
                    ->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('payout_proofs')) {
            return;
        }

        if (Schema::hasColumn('payout_proofs', 'reimbursement_id')) {
            $hasReimbursementFk = collect(Schema::getForeignKeys('payout_proofs'))
                ->contains(fn (array $fk) => ($fk['columns'] ?? []) === ['reimbursement_id']);

            Schema::table('payout_proofs', function (Blueprint $table) use ($hasReimbursementFk) {
                if ($hasReimbursementFk) {
                    $table->dropForeign(['reimbursement_id']);
                }
                $table->dropIndex('payout_proofs_reimbursement_idx');
                $table->dropColumn('reimbursement_id');
            });
        }
    }
};
