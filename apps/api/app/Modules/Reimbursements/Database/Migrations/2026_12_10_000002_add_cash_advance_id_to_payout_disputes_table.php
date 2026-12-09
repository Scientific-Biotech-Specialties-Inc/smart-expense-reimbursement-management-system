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

        if (!Schema::hasColumn('payout_disputes', 'cash_advance_id')) {
            Schema::table('payout_disputes', function (Blueprint $table) {
                $table->unsignedBigInteger('cash_advance_id')->nullable()->after('payout_id');
                $table->index('cash_advance_id', 'payout_disputes_cash_advance_idx');
                $table->foreign('cash_advance_id')
                    ->references('id')
                    ->on('cash_advances')
                    ->cascadeOnDelete();
            });
        }

        if (Schema::hasColumn('payout_disputes', 'payout_id')) {
            $hasPayoutFk = collect(Schema::getForeignKeys('payout_disputes'))
                ->contains(fn (array $fk) => ($fk['columns'] ?? []) === ['payout_id']);

            Schema::table('payout_disputes', function (Blueprint $table) use ($hasPayoutFk) {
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
        if (!Schema::hasTable('payout_disputes') || !Schema::hasColumn('payout_disputes', 'cash_advance_id')) {
            return;
        }

        Schema::table('payout_disputes', function (Blueprint $table) {
            $table->dropForeign(['cash_advance_id']);
            $table->dropIndex('payout_disputes_cash_advance_idx');
            $table->dropColumn('cash_advance_id');
        });
    }
};
