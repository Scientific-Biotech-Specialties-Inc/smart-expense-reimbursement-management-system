<?php

namespace App\Modules\Reimbursements\Console\Commands;

use App\Modules\AuditLogs\Services\AuditLogService;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Penalties\Services\PenaltyStrikeService;
use App\Modules\Reimbursements\Models\Payout;
use App\Modules\Shared\Services\BusinessDayCalculator;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ProcessPayoutRemindersCommand extends Command
{
    protected $signature = 'payouts:process-reminders';

    protected $description = 'Send business-day payout confirmation reminders (Day 1 & Day 3) and apply overdue penalty holds.';

    public function handle(
        BusinessDayCalculator $calculator,
        PenaltyStrikeService $strikeService
    ): int {
        $timezone = (string) (config('serms_holidays.timezone') ?: 'Asia/Manila');
        $now = Carbon::now($timezone);

        if (!$calculator->isBusinessDay($now)) {
            $this->info("Skipping payout reminders: {$now->format('M j, Y')} is not a business day.");

            return self::SUCCESS;
        }

        $payoutIds = Payout::query()
            ->where('status', Payout::STATUS_DISBURSED)
            ->whereNotNull('response_due_at')
            ->whereNull('confirmed_at')
            ->whereNull('acknowledged_at')
            ->whereHas('reimbursement')
            ->orderBy('id')
            ->pluck('id');

        $day1Sent = 0;
        $day3Sent = 0;
        $markedOverdue = 0;
        $failures = 0;

        foreach ($payoutIds as $payoutId) {
            try {
                $outcome = DB::transaction(function () use ($payoutId, $now, $timezone, $calculator, $strikeService): string {
                    $payout = Payout::with('reimbursement')
                        ->where('id', $payoutId)
                        ->lockForUpdate()
                        ->first();

                    if (
                        !$payout
                        || $payout->status !== Payout::STATUS_DISBURSED
                        || $payout->confirmed_at !== null
                        || $payout->acknowledged_at !== null
                        || $payout->response_due_at === null
                        || !$payout->reimbursement
                    ) {
                        return 'skipped';
                    }

                    $reimbursement = $payout->reimbursement;
                    $dueAt = $payout->response_due_at->copy()->setTimezone($timezone);

                    if ($now->gt($dueAt)) {
                        $beforeState = $payout->toArray();

                        $payout->update(['status' => Payout::STATUS_OVERDUE]);

                        $afterState = $payout->fresh()->toArray();
                        $afterState['payout_id'] = $payout->id;
                        $afterState['comment'] = 'Payout confirmation deadline (' . $dueAt->format('M j, Y') . ') elapsed without employee confirmation or dispute.';

                        AuditLogService::log(
                            actorId: 0,
                            actorRole: 'system',
                            actionType: 'PAYOUT_OVERDUE_HOLD',
                            entityType: 'reimbursement',
                            entityId: (int) $reimbursement->id,
                            beforeState: $beforeState,
                            afterState: $afterState,
                            ipAddress: '127.0.0.1'
                        );

                        $strikeService->syncUserStrikes((int) $reimbursement->user_id, $now->copy());

                        return 'overdue';
                    }

                    $disbursedRaw = $payout->disbursed_at ?? $payout->granted_at;
                    $disbursedAt = $disbursedRaw ? $disbursedRaw->copy()->setTimezone($timezone) : null;
                    $elapsedDays = $disbursedAt ? $calculator->countElapsedBusinessDays($disbursedAt, $now) : 0;

                    $isDay3Due = $payout->day3_reminder_sent_at === null
                        && $now->lte($dueAt)
                        && $now->isSameDay($dueAt);

                    if ($isDay3Due) {
                        $payout->update(['day3_reminder_sent_at' => $now->copy()->utc()]);

                        NotificationService::notifyPayoutConfirmReminderDay3(
                            userId: (int) $reimbursement->user_id,
                            reimbursementId: (int) $reimbursement->id,
                            referenceNo: (string) $reimbursement->reference_no,
                            amount: $payout->amount,
                            responseDueAt: $dueAt,
                            payoutId: (int) $payout->id
                        );

                        return 'day3';
                    }

                    $isDay1Due = $payout->day1_reminder_sent_at === null
                        && $payout->day3_reminder_sent_at === null
                        && $disbursedAt !== null
                        && $elapsedDays >= 1
                        && $elapsedDays < 3
                        && !$now->isSameDay($dueAt)
                        && $now->lt($dueAt);

                    if ($isDay1Due) {
                        $payout->update(['day1_reminder_sent_at' => $now->copy()->utc()]);

                        NotificationService::notifyPayoutConfirmReminderDay1(
                            userId: (int) $reimbursement->user_id,
                            reimbursementId: (int) $reimbursement->id,
                            referenceNo: (string) $reimbursement->reference_no,
                            amount: $payout->amount,
                            responseDueAt: $dueAt,
                            payoutId: (int) $payout->id
                        );

                        return 'day1';
                    }

                    return 'skipped';
                });

                if ($outcome === 'day1') {
                    $day1Sent++;
                } elseif ($outcome === 'day3') {
                    $day3Sent++;
                } elseif ($outcome === 'overdue') {
                    $markedOverdue++;
                }
            } catch (\Throwable $e) {
                $failures++;
                Log::error('ProcessPayoutRemindersCommand: failed processing payout reminder/hold.', [
                    'payout_id' => $payoutId,
                    'error' => $e->getMessage(),
                ]);
                $this->error("Failed processing payout #{$payoutId}: {$e->getMessage()}");
            }
        }

        $this->info("Payout reminders processed: Day1={$day1Sent}, Day3={$day3Sent}, Overdue={$markedOverdue}, Failures={$failures}.");

        return $failures > 0 ? self::FAILURE : self::SUCCESS;
    }
}
