<?php

namespace App\Modules\AuditLogs\Services;

use App\Modules\AuditLogs\Models\AuditLog;
use App\Modules\CashAdvances\Models\CashAdvance;
use App\Modules\Liquidations\Models\Liquidation;
use App\Modules\Reimbursements\Models\Reimbursement;
use App\Modules\Users\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class AuditLogService
{
    public const ACTION_META = [
        'CLAIM_SUBMITTED' => ['label' => 'Submitted', 'tone' => 'info', 'domain' => 'reimbursement', 'domain_label' => 'Reimbursement'],
        'CLAIM_RESUBMITTED' => ['label' => 'Resubmitted', 'tone' => 'info', 'domain' => 'reimbursement', 'domain_label' => 'Reimbursement'],
        'CLAIM_UPDATED' => ['label' => 'Updated', 'tone' => 'neutral', 'domain' => 'reimbursement', 'domain_label' => 'Reimbursement'],
        'CLAIM_APPROVED' => ['label' => 'Approved', 'tone' => 'success', 'domain' => 'reimbursement', 'domain_label' => 'Reimbursement'],
        'CLAIM_REVISED' => ['label' => 'Revision Requested', 'tone' => 'warning', 'domain' => 'reimbursement', 'domain_label' => 'Reimbursement'],
        'CLAIM_REJECTED' => ['label' => 'Rejected', 'tone' => 'danger', 'domain' => 'reimbursement', 'domain_label' => 'Reimbursement'],
        'CLAIM_GRANTED' => ['label' => 'Claim Granted', 'tone' => 'success', 'domain' => 'reimbursement', 'domain_label' => 'Reimbursement'],
        'CLAIM_REVERTED' => ['label' => 'Reverted to Pending', 'tone' => 'warning', 'domain' => 'reimbursement', 'domain_label' => 'Reimbursement'],
        'PAYOUT_ACKNOWLEDGED' => ['label' => 'Payout Acknowledged', 'tone' => 'success', 'domain' => 'reimbursement', 'domain_label' => 'Reimbursement'],
        'PAYOUT_PROOF_UPLOADED' => ['label' => 'Disbursement Proof Uploaded', 'tone' => 'info', 'domain' => 'reimbursement', 'domain_label' => 'Reimbursement'],
        'PAYOUT_PROOF_REJECTED' => ['label' => 'Disbursement Proof Rejected', 'tone' => 'danger', 'domain' => 'reimbursement', 'domain_label' => 'Reimbursement'],
        'PAYOUT_PROOF_VERIFIED' => ['label' => 'Disbursement Proof Verified', 'tone' => 'success', 'domain' => 'reimbursement', 'domain_label' => 'Reimbursement'],
        'PAYOUT_PROOF_OVERRIDDEN' => ['label' => 'Disbursement Proof Overridden', 'tone' => 'warning', 'domain' => 'reimbursement', 'domain_label' => 'Reimbursement'],
        'PAYOUT_DISBURSED' => ['label' => 'Payout Disbursed', 'tone' => 'success', 'domain' => 'reimbursement', 'domain_label' => 'Reimbursement'],
        'PAYOUT_CONFIRMED' => ['label' => 'Payout Receipt Confirmed', 'tone' => 'success', 'domain' => 'reimbursement', 'domain_label' => 'Reimbursement'],
        'PAYOUT_OVERDUE_HOLD' => ['label' => 'Payout Overdue Hold', 'tone' => 'danger', 'domain' => 'reimbursement', 'domain_label' => 'Reimbursement'],
        'PAYOUT_DISPUTE_OPENED' => ['label' => 'Payout Dispute Opened', 'tone' => 'danger', 'domain' => 'reimbursement', 'domain_label' => 'Reimbursement'],
        'PAYOUT_DISPUTE_PDF_REQUESTED' => ['label' => 'Official Statement PDF Requested', 'tone' => 'warning', 'domain' => 'reimbursement', 'domain_label' => 'Reimbursement'],
        'PAYOUT_DISPUTE_PDF_UPLOADED' => ['label' => 'Official Statement PDF Uploaded', 'tone' => 'info', 'domain' => 'reimbursement', 'domain_label' => 'Reimbursement'],
        'PAYOUT_DISPUTE_RESOLVED' => ['label' => 'Payout Dispute Resolved', 'tone' => 'success', 'domain' => 'reimbursement', 'domain_label' => 'Reimbursement'],
        'PAYOUT_REVERTED_TO_DISBURSED' => ['label' => 'Payout Reverted to Disbursed', 'tone' => 'warning', 'domain' => 'reimbursement', 'domain_label' => 'Reimbursement'],

        'CASH_ADVANCE_SUBMITTED' => ['label' => 'Submitted', 'tone' => 'info', 'domain' => 'cash_advance', 'domain_label' => 'Cash Advance'],
        'CASH_ADVANCE_RESUBMITTED' => ['label' => 'Resubmitted', 'tone' => 'info', 'domain' => 'cash_advance', 'domain_label' => 'Cash Advance'],
        'CASH_ADVANCE_UPDATED' => ['label' => 'Updated', 'tone' => 'neutral', 'domain' => 'cash_advance', 'domain_label' => 'Cash Advance'],
        'CASH_ADVANCE_APPROVED' => ['label' => 'Approved', 'tone' => 'success', 'domain' => 'cash_advance', 'domain_label' => 'Cash Advance'],
        'CASH_ADVANCE_REVISED' => ['label' => 'Revision Requested', 'tone' => 'warning', 'domain' => 'cash_advance', 'domain_label' => 'Cash Advance'],
        'CASH_ADVANCE_REJECTED' => ['label' => 'Rejected', 'tone' => 'danger', 'domain' => 'cash_advance', 'domain_label' => 'Cash Advance'],
        'CASH_ADVANCE_DISBURSED' => ['label' => 'Disbursed', 'tone' => 'success', 'domain' => 'cash_advance', 'domain_label' => 'Cash Advance'],
        'CASH_ADVANCE_REVERTED' => ['label' => 'Reverted to Pending', 'tone' => 'warning', 'domain' => 'cash_advance', 'domain_label' => 'Cash Advance'],
        'CASH_ADVANCE_ACKNOWLEDGED' => ['label' => 'Acknowledged', 'tone' => 'success', 'domain' => 'cash_advance', 'domain_label' => 'Cash Advance'],

        'LIQUIDATION_SUBMITTED' => ['label' => 'Submitted', 'tone' => 'info', 'domain' => 'liquidation', 'domain_label' => 'Liquidation'],
        'LIQUIDATION_RESUBMITTED' => ['label' => 'Resubmitted', 'tone' => 'info', 'domain' => 'liquidation', 'domain_label' => 'Liquidation'],
        'LIQUIDATION_UPDATED' => ['label' => 'Updated', 'tone' => 'neutral', 'domain' => 'liquidation', 'domain_label' => 'Liquidation'],
        'LIQUIDATION_APPROVED' => ['label' => 'Approved & Settled', 'tone' => 'success', 'domain' => 'liquidation', 'domain_label' => 'Liquidation'],
        'LIQUIDATION_REVISED' => ['label' => 'Revision Requested', 'tone' => 'warning', 'domain' => 'liquidation', 'domain_label' => 'Liquidation'],
        'LIQUIDATION_REJECTED' => ['label' => 'Rejected', 'tone' => 'danger', 'domain' => 'liquidation', 'domain_label' => 'Liquidation'],
        'LIQUIDATION_REVERTED' => ['label' => 'Reverted to Pending', 'tone' => 'warning', 'domain' => 'liquidation', 'domain_label' => 'Liquidation'],
        'LIQUIDATION_DELETED' => ['label' => 'Deleted', 'tone' => 'danger', 'domain' => 'liquidation', 'domain_label' => 'Liquidation'],

        'OVERDUE_PENALTY' => ['label' => 'Daily Penalty Applied', 'tone' => 'danger', 'domain' => 'cash_advance', 'domain_label' => 'Cash Advance'],
        'OVERDUE_PENALTY_REVERTED' => ['label' => 'Overdue Penalty Reverted', 'tone' => 'warning', 'domain' => 'cash_advance', 'domain_label' => 'Cash Advance'],
        'PENALTY_SETTLED_VIA_REIMBURSEMENT' => ['label' => 'Penalty Settled via Reimbursement', 'tone' => 'success', 'domain' => 'penalty', 'domain_label' => 'Penalties & Strikes'],
        'PENALTY_SETTLEMENT_SUBMITTED' => ['label' => 'Penalty Settlement Submitted', 'tone' => 'info', 'domain' => 'penalty', 'domain_label' => 'Penalties & Strikes'],
        'PENALTY_SETTLEMENT_VERIFIED' => ['label' => 'Penalty Payment Verified', 'tone' => 'success', 'domain' => 'penalty', 'domain_label' => 'Penalties & Strikes'],
        'PENALTY_SETTLEMENT_REJECTED' => ['label' => 'Penalty Settlement Rejected', 'tone' => 'danger', 'domain' => 'penalty', 'domain_label' => 'Penalties & Strikes'],
        'COMPANY_PAYMENT_ACCOUNT_UPDATED' => ['label' => 'Company Payment Account Updated', 'tone' => 'info', 'domain' => 'penalty', 'domain_label' => 'Penalties & Strikes'],

        'PENALTY_STRIKE_ISSUED' => ['label' => 'Compliance Strike Issued', 'tone' => 'danger', 'domain' => 'penalty', 'domain_label' => 'Penalties & Strikes'],
        'PENALTY_STRIKE_AUTO_CLEARED' => ['label' => 'Compliance Strike Auto-Cleared', 'tone' => 'success', 'domain' => 'penalty', 'domain_label' => 'Penalties & Strikes'],
        'PENALTY_STRIKE_WAIVED' => ['label' => 'Compliance Strike Waived', 'tone' => 'warning', 'domain' => 'penalty', 'domain_label' => 'Penalties & Strikes'],
        'PENALTY_CYCLE_RESET' => ['label' => 'Compliance Strikes Reset', 'tone' => 'success', 'domain' => 'penalty', 'domain_label' => 'Penalties & Strikes'],
        'PENALTY_APPEAL_SUBMITTED' => ['label' => 'Penalty Appeal Submitted', 'tone' => 'info', 'domain' => 'penalty', 'domain_label' => 'Penalties & Strikes'],
        'PENALTY_APPEAL_APPROVED' => ['label' => 'Penalty Appeal Approved', 'tone' => 'success', 'domain' => 'penalty', 'domain_label' => 'Penalties & Strikes'],
        'PENALTY_APPEAL_REJECTED' => ['label' => 'Penalty Appeal Rejected', 'tone' => 'danger', 'domain' => 'penalty', 'domain_label' => 'Penalties & Strikes'],

        'USER_LOGIN' => ['label' => 'Signed In', 'tone' => 'info', 'domain' => 'profile', 'domain_label' => 'Account Security'],
        'PROFILE_UPDATED' => ['label' => 'Profile Details Updated', 'tone' => 'neutral', 'domain' => 'profile', 'domain_label' => 'Profile'],
        'PROFILE_PHOTO_UPDATED' => ['label' => 'Profile Photo Updated', 'tone' => 'info', 'domain' => 'profile', 'domain_label' => 'Profile'],
        'PROFILE_PHOTO_REMOVED' => ['label' => 'Profile Photo Removed', 'tone' => 'warning', 'domain' => 'profile', 'domain_label' => 'Profile'],
        'PASSWORD_CHANGED' => ['label' => 'Password Changed', 'tone' => 'success', 'domain' => 'profile', 'domain_label' => 'Account Security'],
        'SIGNATURE_UPDATED' => ['label' => 'Digital Signature Saved', 'tone' => 'info', 'domain' => 'profile', 'domain_label' => 'Profile'],
        'SIGNATURE_REMOVED' => ['label' => 'Digital Signature Removed', 'tone' => 'warning', 'domain' => 'profile', 'domain_label' => 'Profile'],
        'CMS_VENDOR_SUGGESTED' => ['label' => 'Vendor Suggested to CMS', 'tone' => 'info', 'domain' => 'cms', 'domain_label' => 'CMS Integration'],
        'CMS_CONTRACT_REQUEST_FORWARDED' => ['label' => 'Contract Request Forwarded to CMS', 'tone' => 'info', 'domain' => 'cms', 'domain_label' => 'CMS Integration'],
        'TS_REIMBURSEMENT_RECEIVED' => ['label' => 'Received from Ticketing System', 'tone' => 'info', 'domain' => 'ts', 'domain_label' => 'Ticketing Integration'],
    ];

    private const DIFF_FIELDS = [
        'amount' => 'Amount',
        'penalty_deduction_amount' => 'Penalty Deduction',
        'net_payout_amount' => 'Net Payout',
        'gross_amount' => 'Gross Amount',
        'description' => 'Description',
        'purpose' => 'Purpose',
        'date' => 'Date',
        'expected_disbursement_date' => 'Expected Disbursement Date',
        'expected_liquidation_date' => 'Expected Liquidation Date',
        'total_expense_amount' => 'Total Expenses',
        'outstanding_balance' => 'Outstanding Balance',
        'shortfall_explanation' => 'Shortfall Explanation',
        'user_comment' => 'User Comment',
        'admin_notes' => 'Admin Notes',
        'admin_note' => 'Admin Note',
        'payout_method' => 'Payout Method',
        'payout_method_other' => 'Specified Payout Method',
        'granted_by' => 'Granted By',
        'reference' => 'Reference Number',
        'reference_number' => 'Payout Reference #',
        'override_reason' => 'Override Justification',
        'resolution_notes' => 'Resolution Notes',
        'difference_amount' => 'Re-disbursed Amount',
        'status' => 'Status',
        'revision_count' => 'Revision Count',
        'name' => 'Full Name',
        'first_name' => 'First Name',
        'middle_name' => 'Middle Name',
        'last_name' => 'Last Name',
        'contact_number' => 'Contact Number',
        'contract_id' => 'CMS Contract ID',
        'client_name' => 'Client Name',
        'ticket_id' => 'TS Ticket ID',
        'ticket_number' => 'TS Ticket Number',
        'vendor_status_tag' => 'Vendor Verification Tag',
        'secondary_audit_confirmed_at' => 'Secondary Audit Confirmed At',
        'secondary_audit_by' => 'Secondary Audit By',
        'secondary_audit_note' => 'Secondary Audit Note',
    ];

    /**
     * Log a state mutation event.
     */
    public static function log(
        int $actorId,
        string $actorRole,
        string $actionType,
        string $entityType,
        int $entityId,
        ?array $beforeState = null,
        ?array $afterState = null,
        ?string $ipAddress = null
    ): AuditLog {
        return AuditLog::create([
            'actor_id' => $actorId,
            'actor_role' => $actorRole,
            'action_type' => $actionType,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'before_state' => $beforeState,
            'after_state' => $afterState,
            'ip_address' => $ipAddress ?? request()->ip(),
        ]);
    }

    /**
     * Compute clean, human-readable field diffs between before and after states.
     */
    public static function computeSanitizedDiff(?array $before, ?array $after): array
    {
        if (empty($before) || empty($after)) {
            return [];
        }

        $changes = [];

        foreach (self::DIFF_FIELDS as $key => $label) {
            $hasBefore = array_key_exists($key, $before);
            $hasAfter = array_key_exists($key, $after);

            if (!$hasBefore && !$hasAfter) {
                continue;
            }

            $bVal = $before[$key] ?? null;
            $aVal = $after[$key] ?? null;

            // Normalize values for comparison
            $normB = is_numeric($bVal) ? (string) (float) $bVal : (string) ($bVal ?? '');
            $normA = is_numeric($aVal) ? (string) (float) $aVal : (string) ($aVal ?? '');

            if ($normB !== $normA && ($normB !== '' || $normA !== '')) {
                $formattedBefore = self::formatDiffValue($key, $bVal);
                $formattedAfter = self::formatDiffValue($key, $aVal);

                if ($formattedBefore !== $formattedAfter) {
                    $changes[] = [
                        'field' => $label,
                        'key' => $key,
                        'before' => $formattedBefore,
                        'after' => $formattedAfter,
                    ];
                }
            }
        }

        return $changes;
    }

    private static function formatDiffValue(string $key, $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        if (in_array($key, ['amount', 'total_expense_amount', 'outstanding_balance', 'penalty_deduction_amount', 'net_payout_amount', 'gross_amount', 'difference_amount'], true) && is_numeric($value)) {
            return '₱' . number_format((float) $value, 2);
        }

        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }

        return (string) $value;
    }

    /**
     * Extract human-readable comment or contextual detail from log states.
     */
    public static function extractComment(?array $before, ?array $after, string $actionType): ?string
    {
        $after = $after ?? [];
        $before = $before ?? [];

        if (!empty($after['comment'])) {
            return $after['comment'];
        }
        if ($actionType === 'PENALTY_STRIKE_ISSUED' && !empty($after['reason'])) {
            return (string) $after['reason'];
        }
        if (in_array($actionType, ['PENALTY_STRIKE_WAIVED', 'PENALTY_STRIKE_AUTO_CLEARED'], true) && !empty($after['resolution_note'])) {
            return (string) $after['resolution_note'];
        }
        if ($actionType === 'PENALTY_APPEAL_SUBMITTED' && !empty($after['explanation'])) {
            return (string) $after['explanation'];
        }
        if (in_array($actionType, ['PENALTY_APPEAL_APPROVED', 'PENALTY_APPEAL_REJECTED'], true) && !empty($after['admin_comment'])) {
            return (string) $after['admin_comment'];
        }
        if ($actionType === 'OVERDUE_PENALTY' && isset($after['penalties_added'])) {
            $amt = number_format((float) $after['penalties_added'], 2);
            $days = (int) ($after['days_overdue'] ?? 0);
            return "Penalty assessed: PHP {$amt} ({$days} days overdue)";
        }
        if ($actionType === 'OVERDUE_PENALTY_REVERTED' && isset($after['reverted_days'])) {
            $days = (int) $after['reverted_days'];
            return "Reverted {$days} overdue penalty day(s) after due date adjustment.";
        }
        if (!empty($after['admin_notes'])) {
            return $after['admin_notes'];
        }
        if (!empty($after['admin_note'])) {
            return $after['admin_note'];
        }
        if (!empty($after['rejection_comment'])) {
            return $after['rejection_comment'];
        }
        if (!empty($after['shortfall_explanation'])) {
            return 'Shortfall explanation: ' . $after['shortfall_explanation'];
        }
        if (!empty($after['payout_method'])) {
            $msg = 'Method: ' . $after['payout_method'];
            if (!empty($after['payout_method_other'])) {
                $msg .= ' (' . $after['payout_method_other'] . ')';
            }
            $ref = $after['reference'] ?? $after['reference_number'] ?? null;
            if (!empty($ref)) {
                $msg .= ' (Ref: ' . $ref . ')';
            }
            return $msg;
        }
        if (!empty($after['channel']) && !empty($after['reference'])) {
            return 'Channel: ' . $after['channel'] . ' (Ref: ' . $after['reference'] . ')';
        }

        return null;
    }

    /**
     * Map a raw AuditLog model into normalized audit_trail entry.
     */
    public static function formatLogEntry(AuditLog $log, bool $canManage): array
    {
        $meta = self::ACTION_META[$log->action_type] ?? [
            'label' => ucwords(strtolower(str_replace('_', ' ', $log->action_type))),
            'tone' => 'neutral',
            'domain' => $log->entity_type,
            'domain_label' => ucfirst($log->entity_type),
        ];

        // Revision attempts label augmentation if present in after_state
        $label = $meta['label'];
        $revCount = $log->after_state['revision_count'] ?? null;
        if ($log->action_type === 'CLAIM_REVISED' || $log->action_type === 'CASH_ADVANCE_REVISED' || $log->action_type === 'LIQUIDATION_REVISED') {
            if ($revCount) {
                $label = "Revision Requested (Attempt {$revCount}/3)";
            }
        } elseif ($log->action_type === 'CLAIM_REJECTED' || $log->action_type === 'CASH_ADVANCE_REJECTED' || $log->action_type === 'LIQUIDATION_REJECTED') {
            if ($revCount && $revCount > 2) {
                $label = "Rejected — Revision limit reached ({$revCount}/3)";
            }
        }

        $actor = $log->relationLoaded('actor') && $log->actor ? $log->actor : null;
        $actorName = $actor ? $actor->name : ($log->actor_role === 'system' ? 'System' : 'User #' . $log->actor_id);
        $actorRole = $actor ? ucfirst($actor->role ?? $log->actor_role) : ucfirst($log->actor_role);

        $changes = self::computeSanitizedDiff($log->before_state, $log->after_state);
        $comment = self::extractComment($log->before_state, $log->after_state, $log->action_type);

        return [
            'id' => 'log-' . $log->id,
            'domain' => $meta['domain'],
            'domain_label' => $meta['domain_label'],
            'action_type' => $log->action_type,
            'label' => $label,
            'tone' => $meta['tone'],
            'actor_name' => $actorName,
            'actor_role' => $actorRole,
            'ip_address' => $canManage ? $log->ip_address : null,
            'comment' => $comment,
            'changes' => $changes,
            'created_at' => $log->created_at ? Carbon::parse($log->created_at)->toIso8601String() : null,
        ];
    }

    /**
     * Batch enrich an array/Collection of Reimbursements with audit_trail.
     */
    public static function enrichReimbursements($reimbursements, bool $canManage): void
    {
        if (empty($reimbursements)) {
            return;
        }

        $ids = [];
        foreach ($reimbursements as $rm) {
            if ($rm && isset($rm->id)) {
                $ids[] = $rm->id;
            }
        }

        if (empty($ids)) {
            return;
        }

        $allLogs = AuditLog::with('actor')
            ->where('entity_type', 'reimbursement')
            ->whereIn('entity_id', $ids)
            ->orderBy('id', 'asc')
            ->get()
            ->groupBy('entity_id');

        foreach ($reimbursements as $rm) {
            $logs = $allLogs->get($rm->id, collect());
            $rm->setAttribute('audit_trail', self::buildReimbursementTrail($rm, $logs, $canManage));
        }
    }

    /**
     * Enrich a single Reimbursement model with audit_trail.
     */
    public static function enrichReimbursement(Reimbursement $reimbursement, bool $canManage): Reimbursement
    {
        $logs = AuditLog::with('actor')
            ->where('entity_type', 'reimbursement')
            ->where('entity_id', $reimbursement->id)
            ->orderBy('id', 'asc')
            ->get();

        $reimbursement->setAttribute('audit_trail', self::buildReimbursementTrail($reimbursement, $logs, $canManage));
        return $reimbursement;
    }

    private static function buildReimbursementTrail(Reimbursement $rm, Collection $logs, bool $canManage): array
    {
        $entries = [];
        $loggedActionTypes = [];

        foreach ($logs as $log) {
            $entry = self::formatLogEntry($log, $canManage);
            $entries[] = $entry;
            $loggedActionTypes[] = $log->action_type;
        }

        // Hybrid Fallback: synthesize baseline submission if missing
        if (!in_array('CLAIM_SUBMITTED', $loggedActionTypes, true) && !in_array('TS_REIMBURSEMENT_RECEIVED', $loggedActionTypes, true)) {
            $submitterName = $rm->user ? $rm->user->name : ($rm->submitted_by_name ?? 'Employee');
            $createdAt = $rm->date ?? $rm->created_at;
            $entries[] = [
                'id' => 'synth-submit-' . $rm->id,
                'domain' => 'reimbursement',
                'domain_label' => 'Reimbursement',
                'action_type' => 'CLAIM_SUBMITTED',
                'label' => 'Submitted',
                'tone' => 'info',
                'actor_name' => $submitterName,
                'actor_role' => 'Employee',
                'ip_address' => null,
                'comment' => $rm->user_comment ?? null,
                'changes' => [],
                'created_at' => $createdAt ? Carbon::parse($createdAt)->toIso8601String() : null,
            ];
        }

        // Hybrid Fallback: synthesize approval if approved but not in logs
        if (!in_array('CLAIM_APPROVED', $loggedActionTypes, true) && in_array($rm->status, ['approved', 'granted', 'paid']) && $rm->approved_at) {
            $entries[] = [
                'id' => 'synth-approve-' . $rm->id,
                'domain' => 'reimbursement',
                'domain_label' => 'Reimbursement',
                'action_type' => 'CLAIM_APPROVED',
                'label' => 'Approved',
                'tone' => 'success',
                'actor_name' => $rm->approved_by ?? 'Approver',
                'actor_role' => 'Approver',
                'ip_address' => null,
                'comment' => null,
                'changes' => [],
                'created_at' => Carbon::parse($rm->approved_at)->toIso8601String(),
            ];
        }

        // Hybrid Fallback: synthesize payout grant & acknowledge if present on relation
        if ($rm->relationLoaded('payout') && $rm->payout) {
            $payout = $rm->payout;
            if (!in_array('CLAIM_GRANTED', $loggedActionTypes, true) && $payout->granted_at) {
                $entries[] = [
                    'id' => 'synth-grant-' . $payout->id,
                    'domain' => 'reimbursement',
                    'domain_label' => 'Reimbursement',
                    'action_type' => 'CLAIM_GRANTED',
                    'label' => 'Claim Granted',
                    'tone' => 'success',
                    'actor_name' => $payout->granted_by ?? 'Finance / Admin',
                    'actor_role' => 'Finance',
                    'ip_address' => null,
                    'comment' => 'Method: ' . ($payout->payout_method ?? 'Cash'),
                    'changes' => [],
                    'created_at' => Carbon::parse($payout->granted_at)->toIso8601String(),
                ];
            }

            if (!in_array('PAYOUT_ACKNOWLEDGED', $loggedActionTypes, true) && !in_array('PAYOUT_CONFIRMED', $loggedActionTypes, true) && $payout->acknowledged_at) {
                $entries[] = [
                    'id' => 'synth-ack-' . $payout->id,
                    'domain' => 'reimbursement',
                    'domain_label' => 'Reimbursement',
                    'action_type' => 'PAYOUT_ACKNOWLEDGED',
                    'label' => 'Payout Acknowledged',
                    'tone' => 'success',
                    'actor_name' => $rm->user?->name ?? 'Employee',
                    'actor_role' => 'Employee',
                    'ip_address' => null,
                    'comment' => 'Signed confirmation of payment received.',
                    'changes' => [],
                    'created_at' => Carbon::parse($payout->acknowledged_at)->toIso8601String(),
                ];
            }
        }

        // Sort chronologically ascending
        usort($entries, function ($a, $b) {
            return strcmp($a['created_at'] ?? '', $b['created_at'] ?? '');
        });

        return array_values($entries);
    }

    /**
     * Batch enrich CashAdvances with unified lifecycle audit trail (CashAdvance + linked Liquidations).
     */
    public static function enrichCashAdvances($advances, bool $canManage): void
    {
        if (empty($advances)) {
            return;
        }

        $advanceIds = [];
        $liqIds = [];

        foreach ($advances as $adv) {
            if ($adv && isset($adv->id)) {
                $advanceIds[] = $adv->id;
                if ($adv->relationLoaded('liquidations')) {
                    foreach ($adv->liquidations as $l) {
                        $liqIds[] = $l->id;
                    }
                }
            }
        }

        $allCaLogs = AuditLog::with('actor')
            ->where('entity_type', 'cash_advance')
            ->whereIn('entity_id', $advanceIds)
            ->get()
            ->groupBy('entity_id');

        $allLiqLogs = empty($liqIds) ? collect() : AuditLog::with('actor')
            ->where('entity_type', 'liquidation')
            ->whereIn('entity_id', $liqIds)
            ->get()
            ->groupBy('entity_id');

        foreach ($advances as $adv) {
            $caLogs = $allCaLogs->get($adv->id, collect());
            $advLiqLogs = collect();
            if ($adv->relationLoaded('liquidations')) {
                foreach ($adv->liquidations as $l) {
                    $advLiqLogs = $advLiqLogs->concat($allLiqLogs->get($l->id, collect()));
                }
            }
            $adv->setAttribute('audit_trail', self::buildCashAdvanceLifecycleTrail($adv, $caLogs, $advLiqLogs, $canManage));
        }
    }

    /**
     * Enrich a single CashAdvance model with unified lifecycle audit trail.
     */
    public static function enrichCashAdvance(CashAdvance $advance, bool $canManage): CashAdvance
    {
        $caLogs = AuditLog::with('actor')
            ->where('entity_type', 'cash_advance')
            ->where('entity_id', $advance->id)
            ->get();

        $liqIds = $advance->relationLoaded('liquidations')
            ? $advance->liquidations->pluck('id')->all()
            : Liquidation::where('cash_advance_id', $advance->id)->pluck('id')->all();

        $liqLogs = empty($liqIds) ? collect() : AuditLog::with('actor')
            ->where('entity_type', 'liquidation')
            ->whereIn('entity_id', $liqIds)
            ->get();

        $advance->setAttribute('audit_trail', self::buildCashAdvanceLifecycleTrail($advance, $caLogs, $liqLogs, $canManage));
        return $advance;
    }

    private static function buildCashAdvanceLifecycleTrail(CashAdvance $adv, Collection $caLogs, Collection $liqLogs, bool $canManage): array
    {
        $entries = [];
        $loggedKeys = [];

        foreach ($caLogs as $log) {
            $entry = self::formatLogEntry($log, $canManage);
            $entries[] = $entry;
            $loggedKeys[] = 'ca-' . $log->action_type . '-' . ($log->created_at ? $log->created_at->format('YmdH') : '');
        }

        foreach ($liqLogs as $log) {
            $entry = self::formatLogEntry($log, $canManage);
            $entries[] = $entry;
            $loggedKeys[] = 'liq-' . $log->action_type . '-' . ($log->created_at ? $log->created_at->format('YmdH') : '');
        }

        // Hybrid Fallback: baseline submission
        if (empty(array_filter($loggedKeys, fn($k) => str_starts_with($k, 'ca-CASH_ADVANCE_SUBMITTED')))) {
            $requesterName = $adv->requester ? $adv->requester->name : ($adv->requestedBy ?? 'Employee');
            $createdAt = $adv->date ?? $adv->created_at;
            $entries[] = [
                'id' => 'synth-ca-sub-' . $adv->id,
                'domain' => 'cash_advance',
                'domain_label' => 'Cash Advance',
                'action_type' => 'CASH_ADVANCE_SUBMITTED',
                'label' => 'Submitted',
                'tone' => 'info',
                'actor_name' => $requesterName,
                'actor_role' => 'Employee',
                'ip_address' => null,
                'comment' => $adv->purpose ?? null,
                'changes' => [],
                'created_at' => $createdAt ? Carbon::parse($createdAt)->toIso8601String() : null,
            ];
        }

        // Hybrid Fallback: approval actions
        $approvalActions = $adv->getAttribute('approvalActions') ?? ($adv->relationLoaded('approvalActions') ? $adv->approvalActions : null);
        if ($approvalActions) {
            foreach ($approvalActions as $action) {
                $rawAction = is_array($action) ? ($action['action'] ?? null) : ($action->action ?? null);
                if (!$rawAction) continue;
                $actType = match ($rawAction) {
                    'approved' => 'CASH_ADVANCE_APPROVED',
                    'revised' => 'CASH_ADVANCE_REVISED',
                    default => 'CASH_ADVANCE_REJECTED',
                };
                $actionedAt = is_array($action) ? ($action['actioned_at'] ?? $action['created_at'] ?? null) : ($action->actioned_at ?? $action->created_at ?? null);
                $key = 'ca-' . $actType . '-' . ($actionedAt ? Carbon::parse($actionedAt)->format('YmdH') : '');
                if (!in_array($key, $loggedKeys, true)) {
                    $approver = is_array($action) ? ($action['approver'] ?? null) : ($action->relationLoaded('approver') && $action->approver ? $action->approver->name : null);
                    if (is_array($approver)) {
                        $approverName = $approver['name'] ?? 'Approver';
                    } else {
                        $approverName = $approver ?: 'Approver';
                    }
                    $actionId = is_array($action) ? ($action['id'] ?? uniqid()) : ($action->id ?? uniqid());
                    $comment = is_array($action) ? ($action['comment'] ?? null) : ($action->comment ?? null);
                    $entries[] = [
                        'id' => 'synth-ca-act-' . $actionId,
                        'domain' => 'cash_advance',
                        'domain_label' => 'Cash Advance',
                        'action_type' => $actType,
                        'label' => ucfirst($rawAction),
                        'tone' => $rawAction === 'approved' ? 'success' : ($rawAction === 'revised' ? 'warning' : 'danger'),
                        'actor_name' => $approverName,
                        'actor_role' => 'Approver',
                        'ip_address' => null,
                        'comment' => $comment,
                        'changes' => [],
                        'created_at' => $actionedAt ? Carbon::parse($actionedAt)->toIso8601String() : null,
                    ];
                    $loggedKeys[] = $key;
                }
            }
        }

        // Hybrid Fallback: disbursement
        $disb = $adv->getAttribute('disbursement') ?? ($adv->relationLoaded('disbursement') ? $adv->disbursement : null);
        if ($disb) {
            if (empty(array_filter($loggedKeys, fn ($k) => str_starts_with($k, 'ca-CASH_ADVANCE_DISBURSED')))) {
                $disbId = is_array($disb) ? ($disb['id'] ?? uniqid()) : ($disb->id ?? uniqid());
                $method = is_array($disb) ? ($disb['payout_method'] ?? $disb['channel'] ?? 'N/A') : ($disb->payout_method ?? $disb->channel ?? 'N/A');
                $methodOther = is_array($disb) ? ($disb['payout_method_other'] ?? null) : ($disb->payout_method_other ?? null);
                $methodLabel = ($method === 'Other' && !empty($methodOther)) ? "{$method} ({$methodOther})" : $method;
                $ref = is_array($disb) ? ($disb['reference_number'] ?? 'N/A') : ($disb->reference_number ?? 'N/A');
                $disbAt = is_array($disb) ? ($disb['disbursement_date'] ?? $disb['created_at'] ?? null) : ($disb->disbursement_date ?? $disb->created_at ?? null);
                $disbursedBy = is_array($disb)
                    ? ($disb['granted_by'] ?? $disb['disbursed_by']['name'] ?? $disb['disbursedBy']['name'] ?? null)
                    : ($disb->granted_by ?: ($disb->relationLoaded('disbursedBy') && $disb->disbursedBy ? $disb->disbursedBy->name : null));
                $entries[] = [
                    'id' => 'synth-ca-disb-' . $disbId,
                    'domain' => 'cash_advance',
                    'domain_label' => 'Cash Advance',
                    'action_type' => 'CASH_ADVANCE_DISBURSED',
                    'label' => 'Disbursed',
                    'tone' => 'success',
                    'actor_name' => $disbursedBy ?: 'Finance Officer',
                    'actor_role' => 'Finance',
                    'ip_address' => null,
                    'comment' => "Method: {$methodLabel} (Ref: {$ref})",
                    'changes' => [],
                    'created_at' => $disbAt ? Carbon::parse($disbAt)->toIso8601String() : null,
                ];
                $loggedKeys[] = 'ca-CASH_ADVANCE_DISBURSED';
            }
        }

        // Hybrid Fallback: acknowledgment
        if ($adv->acknowledged_at) {
            if (empty(array_filter($loggedKeys, fn ($k) => str_starts_with($k, 'ca-CASH_ADVANCE_ACKNOWLEDGED')))) {
                $entries[] = [
                    'id' => 'synth-ca-ack-' . $adv->id,
                    'domain' => 'cash_advance',
                    'domain_label' => 'Cash Advance',
                    'action_type' => 'CASH_ADVANCE_ACKNOWLEDGED',
                    'label' => 'Acknowledged',
                    'tone' => 'success',
                    'actor_name' => $adv->requester?->name ?? 'Employee',
                    'actor_role' => 'Employee',
                    'ip_address' => null,
                    'comment' => 'Signed digital receipt of advance funds.',
                    'changes' => [],
                    'created_at' => Carbon::parse($adv->acknowledged_at)->toIso8601String(),
                ];
                $loggedKeys[] = 'ca-CASH_ADVANCE_ACKNOWLEDGED';
            }
        }

        // Hybrid Fallback: overdue penalties
        $penalties = $adv->getAttribute('penalties') ?? ($adv->relationLoaded('penalties') ? $adv->penalties : null);
        if ($penalties) {
            foreach ($penalties as $pen) {
                $penId = is_array($pen) ? ($pen['id'] ?? uniqid()) : ($pen->id ?? uniqid());
                $penAmount = is_array($pen) ? ($pen['penalty_amount'] ?? 50) : ($pen->penalty_amount ?? 50);
                $daysOverdue = is_array($pen) ? ($pen['days_overdue'] ?? 1) : ($pen->days_overdue ?? 1);
                $appliedAt = is_array($pen) ? ($pen['applied_at'] ?? $pen['created_at'] ?? null) : ($pen->applied_at ?? $pen->created_at ?? null);
                $entries[] = [
                    'id' => 'synth-pen-' . $penId,
                    'domain' => 'cash_advance',
                    'domain_label' => 'Cash Advance',
                    'action_type' => 'OVERDUE_PENALTY',
                    'label' => 'Daily Penalty Applied',
                    'tone' => 'danger',
                    'actor_name' => 'System',
                    'actor_role' => 'System',
                    'ip_address' => null,
                    'comment' => 'Penalty assessed: ₱' . number_format((float) $penAmount, 2) . ' (' . $daysOverdue . ' days overdue)',
                    'changes' => [],
                    'created_at' => $appliedAt ? Carbon::parse($appliedAt)->toIso8601String() : null,
                ];
            }
        }

        // Sort chronologically ascending
        usort($entries, function ($a, $b) {
            return strcmp($a['created_at'] ?? '', $b['created_at'] ?? '');
        });

        return array_values($entries);
    }

    /**
     * Enrich a Liquidation model with its unified lifecycle audit trail.
     */
    public static function enrichLiquidation(Liquidation $liquidation, bool $canManage): Liquidation
    {
        $advance = $liquidation->relationLoaded('cashAdvance') && $liquidation->cashAdvance
            ? $liquidation->cashAdvance
            : CashAdvance::with(['requester', 'approvalActions.approver', 'disbursement.disbursedBy', 'penalties'])->find($liquidation->cash_advance_id);

        if ($advance) {
            self::enrichCashAdvance($advance, $canManage);
            $liquidation->setAttribute('audit_trail', $advance->getAttribute('audit_trail'));
        } else {
            $liqLogs = AuditLog::with('actor')
                ->where('entity_type', 'liquidation')
                ->where('entity_id', $liquidation->id)
                ->get();
            $entries = [];
            foreach ($liqLogs as $log) {
                $entries[] = self::formatLogEntry($log, $canManage);
            }
            $liquidation->setAttribute('audit_trail', $entries);
        }

        return $liquidation;
    }

    /**
     * Batch enrich Liquidations.
     */
    public static function enrichLiquidations($liquidations, bool $canManage): void
    {
        foreach ($liquidations as $liq) {
            self::enrichLiquidation($liq, $canManage);
        }
    }

    /**
     * Build a deduplicated, chronological compliance & overdue penalty audit trail for a user.
     *
     * @param  array<int, int>  $userAdvanceIds
     * @return array<int, array<string, mixed>>
     */
    public static function buildUserPenaltyTrail(
        User $user,
        Collection $strikes,
        Collection $monetaryRecords,
        array $userAdvanceIds,
        bool $canManage
    ): array {
        $strikeIds = $strikes->pluck('id')->map(fn ($id) => (int) $id)->filter()->values()->all();
        $advanceIds = array_values(array_unique(array_filter(array_map('intval', $userAdvanceIds))));
        $settlementIds = \Illuminate\Support\Facades\DB::table('penalty_settlements')
            ->where('user_id', (int) $user->id)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $logs = AuditLog::with('actor')
            ->where(function ($q) use ($user, $strikeIds, $advanceIds, $settlementIds) {
                $q->where(function ($uq) use ($user) {
                    $uq->where('entity_type', 'user')
                        ->where('entity_id', (int) $user->id)
                        ->where('action_type', 'PENALTY_CYCLE_RESET');
                });

                if (!empty($strikeIds)) {
                    $q->orWhere(function ($sq) use ($strikeIds) {
                        $sq->where('entity_type', 'penalty_strike')
                            ->whereIn('entity_id', $strikeIds);
                    });
                }

                if (!empty($advanceIds)) {
                    $q->orWhere(function ($cq) use ($advanceIds) {
                        $cq->where('entity_type', 'cash_advance')
                            ->whereIn('entity_id', $advanceIds)
                            ->whereIn('action_type', ['OVERDUE_PENALTY', 'OVERDUE_PENALTY_REVERTED', 'PENALTY_SETTLED_VIA_REIMBURSEMENT']);
                    });
                }

                if (!empty($settlementIds)) {
                    $q->orWhere(function ($psq) use ($settlementIds) {
                        $psq->where('entity_type', 'penalty_settlement')
                            ->whereIn('entity_id', $settlementIds);
                    });
                }
            })
            ->orderBy('created_at', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        $entries = [];
        $loggedStrikeIssued = [];
        $loggedStrikeWaived = [];
        $loggedStrikeAutoCleared = [];
        $loggedOverdueAdvanceIds = [];

        foreach ($logs as $log) {
            $entries[] = self::formatLogEntry($log, $canManage);

            if ($log->entity_type === 'penalty_strike') {
                if ($log->action_type === 'PENALTY_STRIKE_ISSUED') {
                    $loggedStrikeIssued[(int) $log->entity_id] = true;
                } elseif ($log->action_type === 'PENALTY_STRIKE_WAIVED') {
                    $loggedStrikeWaived[(int) $log->entity_id] = true;
                } elseif ($log->action_type === 'PENALTY_STRIKE_AUTO_CLEARED') {
                    $loggedStrikeAutoCleared[(int) $log->entity_id] = true;
                }
            } elseif ($log->entity_type === 'cash_advance' && $log->action_type === 'OVERDUE_PENALTY') {
                $loggedOverdueAdvanceIds[(int) $log->entity_id] = true;
            }
        }

        // Hybrid fallback synthesis for seeded records without raw audit_logs rows
        foreach ($strikes as $strike) {
            $strikeId = (int) $strike->id;
            if (!isset($loggedStrikeIssued[$strikeId])) {
                $entries[] = [
                    'id' => 'synth-strike-issued-' . $strikeId,
                    'domain' => 'penalty',
                    'domain_label' => 'Penalties & Strikes',
                    'action_type' => 'PENALTY_STRIKE_ISSUED',
                    'label' => 'Compliance Strike Issued',
                    'tone' => 'danger',
                    'actor_name' => $strike->issued_by_name ?: 'System',
                    'actor_role' => 'System',
                    'ip_address' => null,
                    'comment' => $strike->reason,
                    'changes' => [],
                    'created_at' => $strike->created_at ? Carbon::parse($strike->created_at)->toIso8601String() : null,
                ];
            }

            if ($strike->status === 'waived' && !isset($loggedStrikeWaived[$strikeId])) {
                $entries[] = [
                    'id' => 'synth-strike-waived-' . $strikeId,
                    'domain' => 'penalty',
                    'domain_label' => 'Penalties & Strikes',
                    'action_type' => 'PENALTY_STRIKE_WAIVED',
                    'label' => 'Compliance Strike Waived',
                    'tone' => 'warning',
                    'actor_name' => 'Administrator',
                    'actor_role' => 'Admin',
                    'ip_address' => null,
                    'comment' => $strike->resolution_note,
                    'changes' => [],
                    'created_at' => $strike->resolved_at ? Carbon::parse($strike->resolved_at)->toIso8601String() : null,
                ];
            } elseif ($strike->status === 'reset' && !isset($loggedStrikeAutoCleared[$strikeId])) {
                $entries[] = [
                    'id' => 'synth-strike-cleared-' . $strikeId,
                    'domain' => 'penalty',
                    'domain_label' => 'Penalties & Strikes',
                    'action_type' => 'PENALTY_STRIKE_AUTO_CLEARED',
                    'label' => 'Compliance Strike Auto-Cleared',
                    'tone' => 'success',
                    'actor_name' => 'System',
                    'actor_role' => 'System',
                    'ip_address' => null,
                    'comment' => $strike->resolution_note,
                    'changes' => [],
                    'created_at' => $strike->resolved_at ? Carbon::parse($strike->resolved_at)->toIso8601String() : null,
                ];
            }
        }

        foreach ($monetaryRecords as $rec) {
            $advanceId = (int) $rec->cash_advance_id;
            if (isset($loggedOverdueAdvanceIds[$advanceId])) {
                continue;
            }
            $ref = $rec->cashAdvance?->reference_no ?? ('CA-' . $advanceId);
            $entries[] = [
                'id' => 'synth-pen-' . (int) $rec->id,
                'domain' => 'cash_advance',
                'domain_label' => 'Cash Advance',
                'action_type' => 'OVERDUE_PENALTY',
                'label' => 'Daily Penalty Applied',
                'tone' => 'danger',
                'actor_name' => 'System',
                'actor_role' => 'System',
                'ip_address' => null,
                'comment' => sprintf(
                    '%s: Penalty assessed PHP %s (%d days overdue)',
                    $ref,
                    number_format((float) $rec->penalty_amount, 2),
                    (int) $rec->days_overdue
                ),
                'changes' => [],
                'created_at' => $rec->created_at ? Carbon::parse($rec->created_at)->toIso8601String() : null,
            ];
        }

        usort($entries, [self::class, 'compareTrailEntries']);

        return array_values($entries);
    }

    /**
     * Compare trail entries chronologically by normalized UTC timestamp (nulls last), tie-breaking on id.
     */
    private static function compareTrailEntries(array $a, array $b): int
    {
        $tsA = self::normalizeTrailTimestamp($a['created_at'] ?? null);
        $tsB = self::normalizeTrailTimestamp($b['created_at'] ?? null);

        if ($tsA !== $tsB) {
            return $tsA <=> $tsB;
        }

        return strcmp((string) ($a['id'] ?? ''), (string) ($b['id'] ?? ''));
    }

    private static function normalizeTrailTimestamp(?string $value): int
    {
        if ($value === null || trim($value) === '') {
            return PHP_INT_MAX;
        }

        try {
            return (int) Carbon::parse($value)->getPreciseTimestamp(6);
        } catch (\Throwable) {
            return PHP_INT_MAX;
        }
    }

    /**
     * Build a deduplicated, chronological cross-module overview activity trail for an employee.
     * Queries audit_logs strictly via indexed (entity_type, entity_id) branches and reuses buildUserPenaltyTrail().
     *
     * @param  array<int, int>|null  $allUserAdvanceIds  All user cash advance IDs (unfiltered by period) for penalty log deduplication.
     * @return array<int, array<string, mixed>>
     */
    public static function buildUserOverviewTrail(
        User $user,
        Collection $reimbursements,
        Collection $cashAdvances,
        Collection $liquidations,
        Collection $strikes,
        Collection $monetaryRecords,
        bool $canManage,
        ?array $allUserAdvanceIds = null
    ): array {
        $rmbById = $reimbursements->keyBy(fn ($r) => (int) $r->id);
        $caById = $cashAdvances->keyBy(fn ($ca) => (int) $ca->id);
        $liqById = $liquidations->keyBy(fn ($liq) => (int) $liq->id);

        $rmbIds = $rmbById->keys()->all();
        $caIds = $caById->keys()->all();
        $liqIds = $liqById->keys()->all();

        $logs = AuditLog::with('actor')
            ->where(function ($q) use ($user, $rmbIds, $caIds, $liqIds) {
                $q->where(function ($uq) use ($user) {
                    $uq->where('entity_type', 'user')
                        ->where('entity_id', (int) $user->id)
                        ->where('action_type', '!=', 'PENALTY_CYCLE_RESET');
                });

                if (!empty($rmbIds)) {
                    $q->orWhere(function ($rq) use ($rmbIds) {
                        $rq->where('entity_type', 'reimbursement')
                            ->whereIn('entity_id', $rmbIds);
                    });
                }

                if (!empty($caIds)) {
                    $q->orWhere(function ($cq) use ($caIds) {
                        $cq->where('entity_type', 'cash_advance')
                            ->whereIn('entity_id', $caIds)
                            ->whereNotIn('action_type', ['OVERDUE_PENALTY', 'OVERDUE_PENALTY_REVERTED']);
                    });
                }

                if (!empty($liqIds)) {
                    $q->orWhere(function ($lq) use ($liqIds) {
                        $lq->where('entity_type', 'liquidation')
                            ->whereIn('entity_id', $liqIds);
                    });
                }
            })
            ->orderBy('created_at', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        $entries = [];
        $seenEntityActions = [];

        foreach ($logs as $log) {
            $entry = self::formatLogEntry($log, $canManage);
            $entityId = (int) $log->entity_id;

            if ($log->entity_type === 'reimbursement' && $rmbById->has($entityId)) {
                $entry['domain_label'] = 'Reimbursement · ' . $rmbById->get($entityId)->reference_no;
            } elseif ($log->entity_type === 'cash_advance' && $caById->has($entityId)) {
                $entry['domain_label'] = 'Cash Advance · ' . $caById->get($entityId)->reference_no;
            } elseif ($log->entity_type === 'liquidation' && $liqById->has($entityId)) {
                $liqRef = 'LIQ-' . str_pad((string) $entityId, 5, '0', STR_PAD_LEFT);
                $entry['domain_label'] = 'Liquidation · ' . $liqRef;
            }

            $entries[] = $entry;
            $seenEntityActions["{$log->entity_type}:{$entityId}:{$log->action_type}"] = true;
        }

        // Synthesize baseline creation entries for seeded records lacking raw audit_logs rows
        $submitterName = $user->name ?: 'Employee';
        $submitterRole = ucfirst($user->role ?? 'employee');

        foreach ($reimbursements as $rmb) {
            $id = (int) $rmb->id;
            $hasSubmitLog = isset($seenEntityActions["reimbursement:{$id}:CLAIM_SUBMITTED"])
                || isset($seenEntityActions["reimbursement:{$id}:TS_REIMBURSEMENT_RECEIVED"]);

            if (!$hasSubmitLog) {
                $createdAt = $rmb->created_at ?? $rmb->date;
                $entries[] = [
                    'id' => 'synth-ov-rmb-' . $id,
                    'domain' => 'reimbursement',
                    'domain_label' => 'Reimbursement · ' . $rmb->reference_no,
                    'action_type' => 'CLAIM_SUBMITTED',
                    'label' => 'Submitted',
                    'tone' => 'info',
                    'actor_name' => $rmb->submitted_by_name ?: $submitterName,
                    'actor_role' => $submitterRole,
                    'ip_address' => null,
                    'comment' => $rmb->description ?: null,
                    'changes' => [],
                    'created_at' => $createdAt ? Carbon::parse($createdAt)->toIso8601String() : null,
                ];
            }
        }

        foreach ($cashAdvances as $ca) {
            $id = (int) $ca->id;
            if (!isset($seenEntityActions["cash_advance:{$id}:CASH_ADVANCE_SUBMITTED"])) {
                $createdAt = $ca->submitted_at ?? $ca->created_at;
                $entries[] = [
                    'id' => 'synth-ov-ca-' . $id,
                    'domain' => 'cash_advance',
                    'domain_label' => 'Cash Advance · ' . $ca->reference_no,
                    'action_type' => 'CASH_ADVANCE_SUBMITTED',
                    'label' => 'Submitted',
                    'tone' => 'info',
                    'actor_name' => $submitterName,
                    'actor_role' => $submitterRole,
                    'ip_address' => null,
                    'comment' => $ca->purpose ?: null,
                    'changes' => [],
                    'created_at' => $createdAt ? Carbon::parse($createdAt)->toIso8601String() : null,
                ];
            }
        }

        foreach ($liquidations as $liq) {
            $id = (int) $liq->id;
            if (!isset($seenEntityActions["liquidation:{$id}:LIQUIDATION_SUBMITTED"])) {
                $liqRef = 'LIQ-' . str_pad((string) $id, 5, '0', STR_PAD_LEFT);
                $entries[] = [
                    'id' => 'synth-ov-liq-' . $id,
                    'domain' => 'liquidation',
                    'domain_label' => 'Liquidation · ' . $liqRef,
                    'action_type' => 'LIQUIDATION_SUBMITTED',
                    'label' => 'Submitted',
                    'tone' => 'info',
                    'actor_name' => $submitterName,
                    'actor_role' => $submitterRole,
                    'ip_address' => null,
                    'comment' => $liq->shortfall_explanation ?: null,
                    'changes' => [],
                    'created_at' => $liq->created_at ? Carbon::parse($liq->created_at)->toIso8601String() : null,
                ];
            }
        }

        // Reuse compliance/penalty trail synthesis (strikes, auto-clears, daily overdue penalties)
        $penaltyEntries = self::buildUserPenaltyTrail(
            user: $user,
            strikes: $strikes,
            monetaryRecords: $monetaryRecords,
            userAdvanceIds: $allUserAdvanceIds ?? $caIds,
            canManage: $canManage
        );

        $merged = array_merge($entries, $penaltyEntries);

        usort($merged, [self::class, 'compareTrailEntries']);

        return array_values($merged);
    }
}
