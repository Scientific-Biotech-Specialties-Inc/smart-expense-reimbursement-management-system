<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (!Schema::hasTable('payout_disputes')) {
            return;
        }

        Schema::table('payout_disputes', function (Blueprint $table) {
            if (!Schema::hasColumn('payout_disputes', 'reason_category')) {
                $table->enum('reason_category', ['not_credited', 'wrong_account', 'wrong_amount'])
                    ->nullable()
                    ->after('official_pdf_proof_id');
            }

            if (!Schema::hasColumn('payout_disputes', 'actual_amount_received')) {
                $table->decimal('actual_amount_received', 12, 2)
                    ->nullable()
                    ->after('reason_category');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('payout_disputes')) {
            return;
        }

        Schema::table('payout_disputes', function (Blueprint $table) {
            $columns = [];
            if (Schema::hasColumn('payout_disputes', 'actual_amount_received')) {
                $columns[] = 'actual_amount_received';
            }
            if (Schema::hasColumn('payout_disputes', 'reason_category')) {
                $columns[] = 'reason_category';
            }
            if (!empty($columns)) {
                $table->dropColumn($columns);
            }
        });
    }
};
