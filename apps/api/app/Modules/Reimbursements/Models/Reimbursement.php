<?php

namespace App\Modules\Reimbursements\Models;

use Illuminate\Database\Eloquent\Model;
use App\Modules\Users\Models\User;
use App\Modules\Users\Models\UserPayoutAccount;
use App\Modules\Shared\Traits\ResolvesReportUrl;

class Reimbursement extends Model
{
    use ResolvesReportUrl;

    public const PAYOUT_CHANNEL_BANK = 'bank';
    public const PAYOUT_CHANNEL_EWALLET = 'ewallet';
    public const PAYOUT_CHANNEL_PENALTY_OFFSET = 'penalty_offset';

    protected $appends = [
        'report_url',
        'fast_track_eligible',
        'vendor_audit_required',
        'unverified_vendors',
        'reference_no',
    ];

    protected $fillable = [
        'report_template_data',
        'user_id',
        'receipt_id',
        'liquidation_id',
        'description',
        'user_comment',
        'expense_category_id',
        'contract_id',
        'client_name',
        'ticket_id',
        'ticket_number',
        'event_type',
        'amount',
        'penalty_deduction_amount',
        'net_payout_amount',
        'date',
        'status',
        'revision_count',
        'rejection_comment',
        'report_file_path',
        'admin_notes',
        'submitted_by_name',
        'approved_by',
        'approved_at',
        'secondary_audit_confirmed_at',
        'secondary_audit_by',
        'secondary_audit_note',
        'source_system',
        'source_submission_id',
        'prs_activity_id',
        'is_request',
        'payout_account_id',
        'payout_channel_type',
        'payout_method',
        'payout_method_other',
        'payout_provider',
        'payout_account_name',
        'payout_account_last4',
        'payout_account_number_encrypted',
        'use_profile_default',
    ];

    protected $hidden = [
        'payout_account_number_encrypted',
    ];

    protected $casts = [
        'contract_id' => 'integer',
        'liquidation_id' => 'integer',
        'ticket_id' => 'integer',
        'prs_activity_id' => 'integer',
        'payout_account_id' => 'integer',
        'use_profile_default' => 'boolean',
        'payout_account_number_encrypted' => 'encrypted',
        'amount' => 'decimal:2',
        'penalty_deduction_amount' => 'decimal:2',
        'net_payout_amount' => 'decimal:2',
        'date' => 'date',
        'approved_at' => 'datetime',
        'secondary_audit_confirmed_at' => 'datetime',
        'is_request' => 'boolean',
        'report_template_data' => 'array',
    ];

    public function getReferenceNoAttribute(): string
    {
        if (!$this->id) {
            return '';
        }

        $year = $this->created_at ? $this->created_at->format('Y') : date('Y');

        return 'RMB-' . $year . '-' . str_pad((string) $this->id, 5, '0', STR_PAD_LEFT);
    }

    private function resolvedReceipts()
    {
        if (!$this->exists) {
            return collect();
        }

        $receipts = $this->relationLoaded('receipts')
            ? $this->receipts
            : $this->receipts()->get();

        if ($receipts->isEmpty() && $this->receipt_id) {
            $single = $this->relationLoaded('receipt') ? $this->receipt : $this->receipt()->first();
            return $single ? collect([$single]) : collect();
        }

        return $receipts;
    }

    public function getVendorAuditRequiredAttribute(): bool
    {
        return $this->resolvedReceipts()->contains(
            fn ($receipt) => (bool) $receipt->vendor_audit_required || (bool) $receipt->vendor_flagged
        );
    }

    public function getFastTrackEligibleAttribute(): bool
    {
        $receipts = $this->resolvedReceipts();
        if ($receipts->isEmpty()) {
            return false;
        }

        return $receipts->every(function ($receipt) {
            return (bool) $receipt->vendor_accredited
                && !$receipt->vendor_audit_required
                && !$receipt->vendor_flagged
                && !$receipt->ocr_flagged
                && $receipt->rejection_code !== 'duplicate'
                && $receipt->status !== 'rejected';
        });
    }

    public function getUnverifiedVendorsAttribute(): array
    {
        return $this->resolvedReceipts()
            ->filter(fn ($receipt) => (bool) $receipt->vendor_audit_required || (bool) $receipt->vendor_flagged)
            ->map(function ($receipt) {
                $name = trim((string) $receipt->vendor_name) ?: 'Unknown Vendor';
                $tin = trim((string) $receipt->tin);
                return $tin !== '' ? "{$name} (TIN: {$tin})" : $name;
            })
            ->unique()
            ->values()
            ->all();
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function receipt()
    {
        return $this->belongsTo(Receipt::class);
    }

    public function liquidation()
    {
        return $this->belongsTo(\App\Modules\Liquidations\Models\Liquidation::class);
    }

    public function receipts()
    {
        return $this->belongsToMany(Receipt::class, 'reimbursement_receipts');
    }

    public function expenseCategory()
    {
        return $this->belongsTo(ExpenseCategory::class, 'expense_category_id');
    }

    public function payout()
    {
        return $this->hasOne(Payout::class);
    }

    public function preGrantProofs()
    {
        return $this->hasMany(PayoutProof::class, 'reimbursement_id')->whereNull('payout_id');
    }

    public function latestPreGrantProof()
    {
        return $this->hasOne(PayoutProof::class, 'reimbursement_id')
            ->whereNull('payout_id')
            ->latestOfMany('id');
    }

    public function payoutAccount()
    {
        return $this->belongsTo(UserPayoutAccount::class, 'payout_account_id')->withTrashed();
    }

    public function penaltyPayments()
    {
        return $this->hasMany(\App\Modules\Penalties\Models\PenaltyPayment::class);
    }
}

