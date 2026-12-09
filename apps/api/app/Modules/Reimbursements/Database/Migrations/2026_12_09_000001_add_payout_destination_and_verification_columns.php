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
        if (Schema::hasTable('reimbursements')) {
            $hasUserPayoutAccounts = Schema::hasTable('user_payout_accounts');
            $driver = DB::getDriverName();

            if (!Schema::hasColumn('reimbursements', 'payout_account_id')) {
                if ($driver === 'sqlite' && $hasUserPayoutAccounts) {
                    // SQLite ignores PRAGMA foreign_keys = 0 inside transactions; inline REFERENCES
                    // avoids a table rebuild that would cascade-delete existing payouts.
                    DB::statement('ALTER TABLE "reimbursements" ADD COLUMN "payout_account_id" integer null references "user_payout_accounts"("id") on delete set null');
                    Schema::table('reimbursements', function (Blueprint $table) {
                        $table->index('payout_account_id', 'reimbursements_payout_account_idx');
                    });
                } else {
                    Schema::table('reimbursements', function (Blueprint $table) use ($hasUserPayoutAccounts) {
                        $table->unsignedBigInteger('payout_account_id')->nullable();
                        $table->index('payout_account_id', 'reimbursements_payout_account_idx');

                        if ($hasUserPayoutAccounts) {
                            $table->foreign('payout_account_id')
                                ->references('id')
                                ->on('user_payout_accounts')
                                ->nullOnDelete();
                        }
                    });
                }
            }

            Schema::table('reimbursements', function (Blueprint $table) {
                if (!Schema::hasColumn('reimbursements', 'payout_channel_type')) {
                    $table->enum('payout_channel_type', ['bank', 'ewallet', 'cash', 'penalty_offset'])->nullable();
                }
                if (!Schema::hasColumn('reimbursements', 'payout_provider')) {
                    $table->string('payout_provider', 80)->nullable();
                }
                if (!Schema::hasColumn('reimbursements', 'payout_account_name')) {
                    $table->string('payout_account_name', 150)->nullable();
                }
                if (!Schema::hasColumn('reimbursements', 'payout_account_last4')) {
                    $table->char('payout_account_last4', 4)->nullable();
                }
            });
        }

        if (Schema::hasTable('payouts')) {
            $addedStatus = !Schema::hasColumn('payouts', 'status');

            Schema::table('payouts', function (Blueprint $table) {
                if (!Schema::hasColumn('payouts', 'status')) {
                    $table->enum('status', [
                        'pending_proof',
                        'verifying',
                        'disbursed',
                        'confirmed',
                        'overdue',
                        'disputed',
                    ])->default('pending_proof');
                    $table->index('status', 'payouts_status_idx');
                }
                if (!Schema::hasColumn('payouts', 'disbursed_at')) {
                    $table->timestamp('disbursed_at')->nullable();
                }
                if (!Schema::hasColumn('payouts', 'response_due_at')) {
                    $table->timestamp('response_due_at')->nullable();
                }
                if (!Schema::hasColumn('payouts', 'timer_paused_at')) {
                    $table->timestamp('timer_paused_at')->nullable();
                }
                if (!Schema::hasColumn('payouts', 'remaining_business_seconds')) {
                    $table->unsignedInteger('remaining_business_seconds')->nullable();
                }
                if (!Schema::hasColumn('payouts', 'confirmed_at')) {
                    $table->timestamp('confirmed_at')->nullable();
                }
                if (!Schema::hasColumn('payouts', 'day1_reminder_sent_at')) {
                    $table->timestamp('day1_reminder_sent_at')->nullable();
                }
                if (!Schema::hasColumn('payouts', 'day3_reminder_sent_at')) {
                    $table->timestamp('day3_reminder_sent_at')->nullable();
                }
            });

            if ($addedStatus) {
                DB::table('payouts')
                    ->whereNotNull('acknowledged_at')
                    ->update(['status' => 'confirmed']);

                DB::table('payouts')
                    ->whereNull('acknowledged_at')
                    ->update(['status' => 'disbursed']);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('payouts')) {
            if (Schema::hasIndex('payouts', 'payouts_status_idx')) {
                Schema::table('payouts', function (Blueprint $table) {
                    $table->dropIndex('payouts_status_idx');
                });
            }

            Schema::table('payouts', function (Blueprint $table) {
                $columns = [
                    'day3_reminder_sent_at',
                    'day1_reminder_sent_at',
                    'confirmed_at',
                    'remaining_business_seconds',
                    'timer_paused_at',
                    'response_due_at',
                    'disbursed_at',
                    'status',
                ];

                foreach ($columns as $column) {
                    if (Schema::hasColumn('payouts', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }

        if (Schema::hasTable('reimbursements')) {
            $hasFk = collect(Schema::getForeignKeys('reimbursements'))
                ->contains(fn (array $fk) => ($fk['columns'] ?? []) === ['payout_account_id']);

            if ($hasFk) {
                Schema::table('reimbursements', function (Blueprint $table) {
                    $table->dropForeign(['payout_account_id']);
                });
            }

            if (Schema::hasIndex('reimbursements', 'reimbursements_payout_account_idx')) {
                Schema::table('reimbursements', function (Blueprint $table) {
                    $table->dropIndex('reimbursements_payout_account_idx');
                });
            }

            Schema::table('reimbursements', function (Blueprint $table) {
                $columns = [
                    'payout_account_last4',
                    'payout_account_name',
                    'payout_provider',
                    'payout_channel_type',
                    'payout_account_id',
                ];

                foreach ($columns as $column) {
                    if (Schema::hasColumn('reimbursements', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }
    }
};
