<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (!Schema::hasTable('cash_advances')) {
            return;
        }

        $hasUserPayoutAccounts = Schema::hasTable('user_payout_accounts');
        $driver = DB::getDriverName();

        if (!Schema::hasColumn('cash_advances', 'payout_account_id')) {
            if ($driver === 'sqlite' && $hasUserPayoutAccounts) {
                DB::statement('ALTER TABLE "cash_advances" ADD COLUMN "payout_account_id" integer null references "user_payout_accounts"("id") on delete set null');
                Schema::table('cash_advances', function (Blueprint $table) {
                    $table->index('payout_account_id', 'cash_advances_payout_account_idx');
                });
            } else {
                Schema::table('cash_advances', function (Blueprint $table) use ($hasUserPayoutAccounts) {
                    $table->unsignedBigInteger('payout_account_id')->nullable();
                    $table->index('payout_account_id', 'cash_advances_payout_account_idx');

                    if ($hasUserPayoutAccounts) {
                        $table->foreign('payout_account_id')
                            ->references('id')
                            ->on('user_payout_accounts')
                            ->nullOnDelete();
                    }
                });
            }
        }

        Schema::table('cash_advances', function (Blueprint $table) {
            if (!Schema::hasColumn('cash_advances', 'payout_channel_type')) {
                $table->string('payout_channel_type', 30)->nullable();
            }
            if (!Schema::hasColumn('cash_advances', 'payout_method')) {
                $table->string('payout_method', 60)->nullable();
            }
            if (!Schema::hasColumn('cash_advances', 'payout_method_other')) {
                $table->string('payout_method_other', 255)->nullable();
            }
            if (!Schema::hasColumn('cash_advances', 'payout_provider')) {
                $table->string('payout_provider', 80)->nullable();
            }
            if (!Schema::hasColumn('cash_advances', 'payout_account_name')) {
                $table->string('payout_account_name', 150)->nullable();
            }
            if (!Schema::hasColumn('cash_advances', 'payout_account_last4')) {
                $table->char('payout_account_last4', 4)->nullable();
            }
            if (!Schema::hasColumn('cash_advances', 'use_profile_default')) {
                $table->boolean('use_profile_default')->default(false);
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('cash_advances')) {
            return;
        }

        $driver = DB::getDriverName();
        if (Schema::hasColumn('cash_advances', 'payout_account_id') && $driver !== 'sqlite') {
            Schema::table('cash_advances', function (Blueprint $table) {
                $table->dropForeign(['payout_account_id']);
            });
        }

        if (Schema::hasIndex('cash_advances', 'cash_advances_payout_account_idx')) {
            Schema::table('cash_advances', function (Blueprint $table) {
                $table->dropIndex('cash_advances_payout_account_idx');
            });
        }

        $columns = array_values(array_filter([
            'use_profile_default',
            'payout_account_last4',
            'payout_account_name',
            'payout_provider',
            'payout_method_other',
            'payout_method',
            'payout_channel_type',
            'payout_account_id',
        ], fn (string $col) => Schema::hasColumn('cash_advances', $col)));

        if (!empty($columns)) {
            Schema::table('cash_advances', function (Blueprint $table) use ($columns) {
                $table->dropColumn($columns);
            });
        }
    }
};
