<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('cash_advance_disbursements') || Schema::hasColumn('cash_advance_disbursements', 'payout_proof_id')) {
            return;
        }

        Schema::table('cash_advance_disbursements', function (Blueprint $table) {
            $table->foreignId('payout_proof_id')->nullable()->after('reference_number')
                ->constrained('payout_proofs')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('cash_advance_disbursements') || !Schema::hasColumn('cash_advance_disbursements', 'payout_proof_id')) {
            return;
        }

        Schema::table('cash_advance_disbursements', function (Blueprint $table) {
            $table->dropForeign(['payout_proof_id']);
            $table->dropColumn('payout_proof_id');
        });
    }
};
