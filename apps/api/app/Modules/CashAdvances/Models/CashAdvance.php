<?php

namespace App\Modules\CashAdvances\Models;

use Illuminate\Database\Eloquent\Model;
use App\Modules\Users\Models\User;
use App\Modules\Users\Models\UserPayoutAccount;

class CashAdvance extends Model
{
    protected $appends = [
        'reference_no',
    ];

    protected $fillable = [
        'user_id',
        'purpose',
        'contract_id',
        'client_name',
        'amount',
        'outstanding_balance',
        'expected_disbursement_date',
        'expected_liquidation_date',
        'status',
        'revision_count',
        'signature',
        'acknowledged_at',
        'report_template_data',
        'source_system',
        'itinerary_id',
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
        'contract_id'         => 'integer',
        'itinerary_id'        => 'integer',
        'payout_account_id'   => 'integer',
        'use_profile_default' => 'boolean',
        'payout_account_number_encrypted' => 'encrypted',
        'amount'              => 'decimal:2',
        'outstanding_balance' => 'decimal:2',
        'expected_disbursement_date' => 'date',
        'expected_liquidation_date'  => 'date',
        'acknowledged_at'    => 'datetime',
        'report_template_data' => 'array',
    ];

    public function getReferenceNoAttribute(): string
    {
        if (!$this->id) {
            return '';
        }

        $year = $this->created_at ? $this->created_at->format('Y') : date('Y');

        return 'CA-' . $year . '-' . str_pad((string) $this->id, 5, '0', STR_PAD_LEFT);
    }

    public function requester()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function payoutAccount()
    {
        return $this->belongsTo(UserPayoutAccount::class, 'payout_account_id')->withTrashed();
    }

    public function document()
    {
        return $this->hasOne(CashAdvanceDocument::class);
    }

    public function documents()
    {
        return $this->hasOne(CashAdvanceDocument::class);
    }

    public function approvalActions()
    {
        return $this->hasMany(CashAdvanceApprovalAction::class);
    }

    public function disbursement()
    {
        return $this->hasOne(CashAdvanceDisbursement::class);
    }

    public function preGrantProofs()
    {
        return $this->hasMany(\App\Modules\Reimbursements\Models\PayoutProof::class, 'cash_advance_id')->whereNull('payout_id');
    }

    public function latestPreGrantProof()
    {
        return $this->hasOne(\App\Modules\Reimbursements\Models\PayoutProof::class, 'cash_advance_id')
            ->whereNull('payout_id')
            ->latestOfMany('id');
    }

    public function disputes()
    {
        return $this->hasMany(\App\Modules\Reimbursements\Models\PayoutDispute::class, 'cash_advance_id');
    }

    public function activeDispute()
    {
        return $this->hasOne(\App\Modules\Reimbursements\Models\PayoutDispute::class, 'cash_advance_id')
            ->whereIn('status', \App\Modules\Reimbursements\Models\PayoutDispute::ACTIVE_STATUSES)
            ->latestOfMany('id');
    }

    public function latestDispute()
    {
        return $this->hasOne(\App\Modules\Reimbursements\Models\PayoutDispute::class, 'cash_advance_id')->latestOfMany('id');
    }

    public function statusHistory()
    {
        return $this->hasMany(CashAdvanceStatusHistory::class);
    }

    public function penalties()
    {
        return $this->hasMany(\App\Modules\Liquidations\Models\PenaltyRecord::class);
    }

    public function penaltyPayments()
    {
        return $this->hasMany(\App\Modules\Penalties\Models\PenaltyPayment::class);
    }

    public function liquidations()
    {
        return $this->hasMany(\App\Modules\Liquidations\Models\Liquidation::class);
    }

    protected static function booted()
    {
        static::updated(function ($cashAdvance) {
            if ($cashAdvance->wasChanged('outstanding_balance')) {
                \Illuminate\Support\Facades\DB::table('liquidations')
                    ->where('cash_advance_id', $cashAdvance->id)
                    ->update(['outstanding_balance' => $cashAdvance->outstanding_balance]);
            }
        });
    }
}

