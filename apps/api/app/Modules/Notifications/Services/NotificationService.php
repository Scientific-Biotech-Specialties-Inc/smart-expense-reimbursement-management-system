<?php

namespace App\Modules\Notifications\Services;

use App\Modules\Notifications\Jobs\SendNotificationEmailJob;
use App\Modules\Notifications\Models\EmailLog;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Shared\Services\ReportGeneratorService;
use App\Modules\Users\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

class NotificationService
{
    public const PAYOUT_DISBURSED = 'payout_disbursed';
    public const PAYOUT_CONFIRM_REMINDER_DAY1 = 'payout_confirm_reminder_day1';
    public const PAYOUT_CONFIRM_REMINDER_DAY3 = 'payout_confirm_reminder_day3';
    public const PAYOUT_CONFIRMED = 'payout_confirmed';
    public const PAYOUT_OVERDUE = 'payout_overdue';
    public const PAYOUT_DISPUTED = 'payout_disputed';
    public const PAYOUT_DISPUTE_AWAITING_PDF = 'payout_dispute_awaiting_pdf';
    public const PAYOUT_DISPUTE_RESOLVED = 'payout_dispute_resolved';
    public const ADMIN_PAYOUT_DISPUTED = 'admin_payout_disputed';
    public const ADMIN_PAYOUT_OFFICIAL_PDF_UPLOADED = 'admin_payout_official_pdf_uploaded';

    /**
     * Format a numeric amount in Philippine Pesos (e.g. ₱4,500.10).
     */
    public static function formatPeso(float|int|string|null $amount): string
    {
        return '₱' . number_format((float) ($amount ?? 0), 2, '.', ',');
    }

    /**
     * Format a numeric amount in canonical SERMS currency format (e.g. PHP 1,250.00).
     */
    public static function formatPhp(float|int|string|null $amount): string
    {
        return app(ReportGeneratorService::class)->formatPeso($amount);
    }

    /**
     * Format a date in SERMS Medium Date format in Asia/Manila (e.g. Dec 14, 2026).
     */
    public static function formatMediumDate(mixed $date, ?string $timezone = null): string
    {
        if (empty($date)) {
            return '--';
        }

        $tz = $timezone ?: (string) (config('serms_holidays.timezone') ?: 'Asia/Manila');

        try {
            $parsed = $date instanceof Carbon
                ? $date->copy()->setTimezone($tz)
                : Carbon::parse($date)->setTimezone($tz);

            return app(ReportGeneratorService::class)->formatMediumDate($parsed);
        } catch (\Throwable) {
            return (string) $date;
        }
    }

    /**
     * Query all admin users (Accounting department or explicit admin/finance roles).
     */
    public static function getAdminUsers(?int $excludeUserId = null): Collection
    {
        $query = User::query()->where(function ($q) {
            $q->whereRaw('LOWER(TRIM(COALESCE(department, ""))) = ?', ['accounting'])
              ->orWhereIn('role', ['admin', 'superadmin', 'finance', 'accounting']);
        });

        if ($excludeUserId !== null) {
            $query->where('id', '!=', $excludeUserId);
        }

        return $query->get();
    }

    /**
     * Enrich metadata with extracted amount, status, and comment/reason so emails always show structured fields.
     */
    private static function enrichMetadata(string $type, string $title, string $message, array $metadata = []): array
    {
        if (empty($metadata['amount']) && preg_match('/(?:₱|PHP\s*)[\d,]+(?:\.\d{2})?/', $message, $amtMatch)) {
            $metadata['amount'] = $amtMatch[0];
        } elseif (isset($metadata['amount']) && is_numeric($metadata['amount'])) {
            $metadata['amount'] = self::formatPeso($metadata['amount']);
        }

        if (empty($metadata['comment']) && preg_match('/(?:comment|note|reason):\s*"([^"]+)"/i', $message, $commentMatch)) {
            $metadata['comment'] = $commentMatch[1];
        }

        if (empty($metadata['status'])) {
            $metadata['status'] = match (true) {
                str_contains($type, 'approved') => 'Approved',
                str_contains($type, 'rejected') => 'Rejected',
                str_contains($type, 'revised') => 'Needs Revision',
                str_contains($type, 'cancelled') => 'Cancelled',
                str_contains($type, 'granted') => 'Granted',
                str_contains($type, 'awaiting_pdf') => 'Awaiting Official PDF',
                str_contains($type, 'dispute_resolved') => 'Resolved',
                str_contains($type, 'disputed') => 'Disputed',
                str_contains($type, 'reminder_day3') => 'Due Today',
                str_contains($type, 'reminder_day1') => 'Disbursed',
                str_contains($type, 'confirmed') => 'Confirmed',
                str_contains($type, 'disbursed') => 'Disbursed',
                str_contains($type, 'settled') => 'Settled',
                str_contains($type, 'submitted') => 'Pending / Submitted',
                str_contains($type, 'signed') || str_contains($type, 'acknowledged') => 'Acknowledged',
                str_contains($type, 'resubmitted') => 'Resubmitted',
                str_contains($type, 'overdue') => 'Overdue',
                str_contains($type, 'due_today') => 'Due Today',
                str_contains($type, 'due_soon') => 'Due Soon',
                default => null,
            };
        }

        if (!empty($metadata['penalty_amount']) && empty($metadata['penalty_formatted'])) {
            $metadata['penalty_formatted'] = self::formatPeso($metadata['penalty_amount']);
        }

        return array_filter($metadata, fn ($v) => $v !== null && $v !== '');
    }

    /**
     * Evaluate user email settings, record an EmailLog row, and dispatch SendNotificationEmailJob if allowed.
     */
    private static function dispatchEmailForNotification(Notification $notification): void
    {
        try {
            $recipient = User::find($notification->user_id);
            if (!$recipient || empty($recipient->email)) {
                return;
            }

            $eval = NotificationPreferenceService::shouldSendEmail($recipient, $notification->type);
            if ($eval['setting_key'] === null) {
                // In-app only notification type (e.g. My Expense draft receipt upload)
                return;
            }

            $subject = '[SERMS] ' . ($notification->title ?: $notification->module);

            if (!$eval['allowed']) {
                EmailLog::create([
                    'notification_id' => $notification->id,
                    'user_id' => $recipient->id,
                    'recipient_email' => $recipient->email,
                    'type' => $notification->type,
                    'setting_key' => $eval['setting_key'],
                    'module' => $notification->module,
                    'record_type' => $notification->record_type,
                    'record_id' => $notification->record_id,
                    'record_link' => $notification->record_link,
                    'subject' => $subject,
                    'status' => $eval['reason'] ?? 'skipped by user setting',
                    'attempts' => 0,
                ]);
                return;
            }

            $emailLog = EmailLog::create([
                'notification_id' => $notification->id,
                'user_id' => $recipient->id,
                'recipient_email' => $recipient->email,
                'type' => $notification->type,
                'setting_key' => $eval['setting_key'],
                'module' => $notification->module,
                'record_type' => $notification->record_type,
                'record_id' => $notification->record_id,
                'record_link' => $notification->record_link,
                'subject' => $subject,
                'status' => 'queued',
                'attempts' => 0,
            ]);

            SendNotificationEmailJob::dispatch($emailLog->id);
        } catch (\Throwable $e) {
            Log::error('NotificationService::dispatchEmailForNotification failed', [
                'notification_id' => $notification->id,
                'user_id' => $notification->user_id,
                'type' => $notification->type,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Create a single unread notification for a target user and queue its email if enabled.
     */
    public static function notifyUser(
        int $userId,
        string $type,
        string $module,
        string $title,
        string $message,
        string $recordLink,
        ?string $recordType = null,
        ?int $recordId = null,
        array $metadata = []
    ): Notification {
        try {
            $enriched = self::enrichMetadata($type, $title, $message, $metadata);

            $notification = Notification::create([
                'user_id' => $userId,
                'type' => $type,
                'module' => $module,
                'title' => $title,
                'message' => $message,
                'record_type' => $recordType,
                'record_id' => $recordId,
                'record_link' => $recordLink,
                'is_read' => false,
                'metadata' => !empty($enriched) ? $enriched : null,
            ]);

            self::dispatchEmailForNotification($notification);

            return $notification;
        } catch (\Throwable $e) {
            Log::error('NotificationService::notifyUser failed', [
                'user_id' => $userId,
                'type' => $type,
                'module' => $module,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    /**
     * Create a single unread notification only if an identical (user_id, type, record_type, record_id)
     * notification does not already exist. Used by daily deadline/overdue checks (G2-071, G2-077).
     */
    public static function notifyOnce(
        int $userId,
        string $type,
        string $module,
        string $title,
        string $message,
        string $recordLink,
        string $recordType,
        int $recordId,
        array $metadata = []
    ): ?Notification {
        $exists = Notification::query()
            ->where('user_id', $userId)
            ->where('type', $type)
            ->where('record_type', $recordType)
            ->where('record_id', $recordId)
            ->exists();

        if ($exists) {
            return null;
        }

        return self::notifyUser(
            userId: $userId,
            type: $type,
            module: $module,
            title: $title,
            message: $message,
            recordLink: $recordLink,
            recordType: $recordType,
            recordId: $recordId,
            metadata: $metadata
        );
    }

    /**
     * Notify all admin users.
     */
    public static function notifyAdmins(
        string $type,
        string $module,
        string $title,
        string $message,
        string $recordLink,
        ?string $recordType = null,
        ?int $recordId = null,
        array $metadata = [],
        ?int $excludeUserId = null
    ): Collection {
        $admins = self::getAdminUsers($excludeUserId);
        $created = collect();

        foreach ($admins as $admin) {
            $created->push(self::notifyUser(
                userId: (int) $admin->id,
                type: $type,
                module: $module,
                title: $title,
                message: $message,
                recordLink: $recordLink,
                recordType: $recordType,
                recordId: $recordId,
                metadata: $metadata
            ));
        }

        return $created;
    }

    /**
     * Notify all admin users once per (type, record_type, record_id).
     */
    public static function notifyAdminsOnce(
        string $type,
        string $module,
        string $title,
        string $message,
        string $recordLink,
        string $recordType,
        int $recordId,
        array $metadata = [],
        ?int $excludeUserId = null
    ): Collection {
        $admins = self::getAdminUsers($excludeUserId);
        $created = collect();

        foreach ($admins as $admin) {
            $notif = self::notifyOnce(
                userId: (int) $admin->id,
                type: $type,
                module: $module,
                title: $title,
                message: $message,
                recordLink: $recordLink,
                recordType: $recordType,
                recordId: $recordId,
                metadata: $metadata
            );
            if ($notif) {
                $created->push($notif);
            }
        }

        return $created;
    }

    /**
     * Template: Disbursement completed and awaiting employee 3-business-day confirmation.
     */
    public static function notifyPayoutDisbursed(
        int $userId,
        int $reimbursementId,
        string $referenceNo,
        float|int|string $amount,
        mixed $responseDueAt,
        int $payoutId,
        ?int $proofId = null
    ): Notification {
        $amountFormatted = self::formatPhp($amount);
        $dueDateFormatted = self::formatMediumDate($responseDueAt);

        return self::notifyUser(
            userId: $userId,
            type: self::PAYOUT_DISBURSED,
            module: 'Reimbursement',
            title: 'Reimbursement Disbursed — Confirmation Required',
            message: "Your reimbursement {$referenceNo} ({$amountFormatted}) has been disbursed. Please review your disbursement proof and confirm receipt by {$dueDateFormatted}.",
            recordLink: "/reimbursements?view={$reimbursementId}",
            recordType: 'reimbursement',
            recordId: $reimbursementId,
            metadata: array_filter([
                'amount' => $amountFormatted,
                'status' => 'Disbursed',
                'response_due_at' => $dueDateFormatted,
                'payout_id' => $payoutId,
                'proof_id' => $proofId,
            ], static fn ($value) => $value !== null)
        );
    }

    /**
     * Template: Business Day 1 confirmation reminder for a disbursed reimbursement payout.
     */
    public static function notifyPayoutConfirmReminderDay1(
        int $userId,
        int $reimbursementId,
        string $referenceNo,
        float|int|string $amount,
        mixed $responseDueAt,
        int $payoutId
    ): Notification {
        return self::notifyPayoutReminder(
            userId: $userId,
            reimbursementId: $reimbursementId,
            referenceNo: $referenceNo,
            amount: $amount,
            responseDueAt: $responseDueAt,
            payoutId: $payoutId,
            type: self::PAYOUT_CONFIRM_REMINDER_DAY1,
            templateKey: 'PAYOUT_CONFIRM_REMINDER_DAY1',
            statusLabel: 'Disbursed',
            title: 'Reminder: Confirm Reimbursement Payout Receipt',
            messageBuilder: static fn (string $ref, string $amt, string $due): string =>
                "Reminder: Your reimbursement {$ref} ({$amt}) has been disbursed and is awaiting your confirmation. Please review your proof and confirm receipt by {$due}."
        );
    }

    /**
     * Template: Business Day 3 final confirmation reminder before penalty hold.
     */
    public static function notifyPayoutConfirmReminderDay3(
        int $userId,
        int $reimbursementId,
        string $referenceNo,
        float|int|string $amount,
        mixed $responseDueAt,
        int $payoutId
    ): Notification {
        return self::notifyPayoutReminder(
            userId: $userId,
            reimbursementId: $reimbursementId,
            referenceNo: $referenceNo,
            amount: $amount,
            responseDueAt: $responseDueAt,
            payoutId: $payoutId,
            type: self::PAYOUT_CONFIRM_REMINDER_DAY3,
            templateKey: 'PAYOUT_CONFIRM_REMINDER_DAY3',
            statusLabel: 'Due Today',
            title: 'Final Reminder: Confirm Payout Receipt Today',
            messageBuilder: static fn (string $ref, string $amt, string $due): string =>
                "Final day before new request hold: Please confirm receipt of your reimbursement {$ref} ({$amt}) by {$due}, or report an issue if funds were not received."
        );
    }

    private static function notifyPayoutReminder(
        int $userId,
        int $reimbursementId,
        string $referenceNo,
        float|int|string $amount,
        mixed $responseDueAt,
        int $payoutId,
        string $type,
        string $templateKey,
        string $statusLabel,
        string $title,
        callable $messageBuilder
    ): Notification {
        $amountFormatted = self::formatPhp($amount);
        $dueDateFormatted = self::formatMediumDate($responseDueAt);

        return self::notifyUser(
            userId: $userId,
            type: $type,
            module: 'Reimbursement',
            title: $title,
            message: $messageBuilder($referenceNo, $amountFormatted, $dueDateFormatted),
            recordLink: "/reimbursements?view={$reimbursementId}",
            recordType: 'reimbursement',
            recordId: $reimbursementId,
            metadata: [
                'template' => $templateKey,
                'amount' => $amountFormatted,
                'status' => $statusLabel,
                'response_due_at' => $dueDateFormatted,
                'payout_id' => $payoutId,
            ]
        );
    }

    /**
     * Template: Employee opened a payout dispute (notifies Finance/Admins and confirms submission to employee).
     *
     * @return array{employee: Notification, admins: Collection}
     */
    public static function notifyPayoutDisputed(
        int $employeeId,
        int $reimbursementId,
        string $referenceNo,
        string $employeeName,
        float|int|string $amount,
        string $reason,
        int $payoutId,
        int $disputeId,
        ?string $reasonCategory = null,
        ?string $reasonCategoryLabel = null
    ): array {
        $amountFormatted = self::formatPhp($amount);

        $employeeNotification = self::notifyUser(
            userId: $employeeId,
            type: self::PAYOUT_DISPUTED,
            module: 'Reimbursement',
            title: 'Payout Dispute Submitted',
            message: "Your dispute for reimbursement {$referenceNo} ({$amountFormatted}) has been logged for Finance review. Your confirmation timer is paused while under review.",
            recordLink: "/reimbursements?view={$reimbursementId}",
            recordType: 'reimbursement',
            recordId: $reimbursementId,
            metadata: array_filter([
                'amount' => $amountFormatted,
                'status' => 'Disputed',
                'reason_category' => $reasonCategory,
                'reason_category_label' => $reasonCategoryLabel,
                'comment' => $reason,
                'payout_id' => $payoutId,
                'dispute_id' => $disputeId,
            ], static fn ($value) => $value !== null)
        );

        $adminNotifications = self::notifyAdmins(
            type: self::ADMIN_PAYOUT_DISPUTED,
            module: 'Reimbursement',
            title: 'Payout Dispute Reported',
            message: "{$employeeName} reported funds not received for reimbursement {$referenceNo} ({$amountFormatted}). Reason: \"{$reason}\"",
            recordLink: "/reimbursements?view={$reimbursementId}",
            recordType: 'reimbursement',
            recordId: $reimbursementId,
            metadata: array_filter([
                'employee_name' => $employeeName,
                'amount' => $amountFormatted,
                'status' => 'Disputed',
                'reason_category' => $reasonCategory,
                'reason_category_label' => $reasonCategoryLabel,
                'comment' => $reason,
                'payout_id' => $payoutId,
                'dispute_id' => $disputeId,
            ], static fn ($value) => $value !== null),
            excludeUserId: $employeeId
        );

        return [
            'employee' => $employeeNotification,
            'admins' => $adminNotifications,
        ];
    }

    /**
     * Template: Finance requested an official bank/e-wallet statement PDF for an open payout dispute.
     */
    public static function notifyPayoutDisputeAwaitingPdf(
        int $userId,
        int $reimbursementId,
        string $referenceNo,
        float|int|string $amount,
        int $payoutId,
        int $disputeId,
        ?string $note = null
    ): Notification {
        $amountFormatted = self::formatPhp($amount);
        $noteSuffix = $note ? " Note: \"{$note}\"" : '';

        return self::notifyUser(
            userId: $userId,
            type: self::PAYOUT_DISPUTE_AWAITING_PDF,
            module: 'Reimbursement',
            title: 'Official Statement PDF Requested for Payout Dispute',
            message: "Finance requested an official bank or e-wallet statement PDF for your disputed reimbursement {$referenceNo} ({$amountFormatted}) to complete verification.{$noteSuffix}",
            recordLink: "/reimbursements?view={$reimbursementId}",
            recordType: 'reimbursement',
            recordId: $reimbursementId,
            metadata: array_filter([
                'amount' => $amountFormatted,
                'status' => 'Awaiting Official PDF',
                'comment' => $note,
                'payout_id' => $payoutId,
                'dispute_id' => $disputeId,
            ], static fn ($value) => $value !== null && $value !== '')
        );
    }

    /**
     * Template: Finance resolved a payout dispute.
     */
    public static function notifyPayoutDisputeResolved(
        int $userId,
        int $reimbursementId,
        string $referenceNo,
        string $outcome,
        string $resolutionNotes,
        float|int|string $amount,
        int $payoutId,
        int $disputeId,
        ?float $differenceAmount = null
    ): Notification {
        $amountFormatted = self::formatPhp($amount);
        $resolvedDateFormatted = self::formatMediumDate(now());
        $outcomeLabel = match ($outcome) {
            'resolved_redisbursed' => 'Re-disbursed',
            'resolved_fee_only' => 'Transfer Fee Shortfall Confirmed',
            'resolved_tampered' => 'Closed (Proof Tamper Finding)',
            default => 'Confirmed Resolved',
        };
        $diffText = $differenceAmount !== null && $differenceAmount > 0
            ? ' Re-disbursed amount: ' . self::formatPhp($differenceAmount) . '.'
            : '';

        return self::notifyUser(
            userId: $userId,
            type: self::PAYOUT_DISPUTE_RESOLVED,
            module: 'Reimbursement',
            title: "Payout Dispute Resolved — {$outcomeLabel}",
            message: "Your payout dispute for reimbursement {$referenceNo} ({$amountFormatted}) has been resolved as {$outcomeLabel} on {$resolvedDateFormatted}.{$diffText} Note: \"{$resolutionNotes}\"",
            recordLink: "/reimbursements?view={$reimbursementId}",
            recordType: 'reimbursement',
            recordId: $reimbursementId,
            metadata: [
                'amount' => $amountFormatted,
                'status' => $outcomeLabel,
                'resolved_at' => $resolvedDateFormatted,
                'comment' => $resolutionNotes,
                'payout_id' => $payoutId,
                'dispute_id' => $disputeId,
            ],
        );
    }

    /**
     * Template: Admin reverted a dispute-closed confirmed payout back to disbursed.
     */
    public static function notifyPayoutRevertedToDisbursed(
        int $userId,
        int $reimbursementId,
        string $referenceNo,
        float|int|string $amount,
        int $payoutId,
        int $disputeId,
        string $reason,
        Carbon $dueAt
    ): Notification {
        $amountFormatted = self::formatPhp($amount);
        $dueDateFormatted = self::formatMediumDate($dueAt);

        return self::notifyUser(
            userId: $userId,
            type: self::PAYOUT_DISBURSED,
            module: 'Reimbursement',
            title: 'Payout Reopened for Confirmation',
            message: "Finance reopened your payout for reimbursement {$referenceNo} ({$amountFormatted}) to Disbursed. Please confirm receipt or report Funds Not Received by {$dueDateFormatted}. Reason: \"{$reason}\"",
            recordLink: "/reimbursements?view={$reimbursementId}",
            recordType: 'reimbursement',
            recordId: $reimbursementId,
            metadata: [
                'amount' => $amountFormatted,
                'status' => 'Disbursed',
                'response_due_at' => $dueDateFormatted,
                'comment' => $reason,
                'payout_id' => $payoutId,
                'dispute_id' => $disputeId,
            ]
        );
    }
}
