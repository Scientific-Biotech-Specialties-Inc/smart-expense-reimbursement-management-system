<?php

namespace App\Modules\Reimbursements\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Payout extends Model
{
    public const STATUS_PENDING_PROOF = 'pending_proof';
    public const STATUS_VERIFYING = 'verifying';
    public const STATUS_DISBURSED = 'disbursed';
    public const STATUS_CONFIRMED = 'confirmed';
    public const STATUS_OVERDUE = 'overdue';
    public const STATUS_DISPUTED = 'disputed';

    protected $fillable = [
        'reimbursement_id',
        'request_date',
        'approved_at',
        'granted_at',
        'approved_by',
        'granted_by',
        'payout_method',
        'payout_method_other',
        'reference_number',
        'amount',
        'gross_amount',
        'penalty_deduction_amount',
        'granter_signature',
        'employee_signature',
        'acknowledged_at',
        'status',
        'disbursed_at',
        'response_due_at',
        'timer_paused_at',
        'remaining_business_seconds',
        'confirmed_at',
        'day1_reminder_sent_at',
        'day3_reminder_sent_at',
    ];

    protected $casts = [
        'request_date' => 'date',
        'approved_at' => 'datetime',
        'granted_at' => 'datetime',
        'acknowledged_at' => 'datetime',
        'disbursed_at' => 'datetime',
        'response_due_at' => 'datetime',
        'timer_paused_at' => 'datetime',
        'remaining_business_seconds' => 'integer',
        'confirmed_at' => 'datetime',
        'day1_reminder_sent_at' => 'datetime',
        'day3_reminder_sent_at' => 'datetime',
        'amount' => 'decimal:2',
        'gross_amount' => 'decimal:2',
        'penalty_deduction_amount' => 'decimal:2',
    ];

    public function reimbursement(): BelongsTo
    {
        return $this->belongsTo(Reimbursement::class);
    }

    public function proofs(): HasMany
    {
        return $this->hasMany(PayoutProof::class, 'payout_id');
    }

    public function disputes(): HasMany
    {
        return $this->hasMany(PayoutDispute::class, 'payout_id');
    }

    public function activeDispute(): HasOne
    {
        return $this->hasOne(PayoutDispute::class, 'payout_id')
            ->ofMany(
                ['id' => 'max'],
                fn ($query) => $query->whereIn('status', PayoutDispute::ACTIVE_STATUSES)
            );
    }

    public function latestResolvedDispute(): HasOne
    {
        return $this->hasOne(PayoutDispute::class, 'payout_id')
            ->ofMany(
                ['id' => 'max'],
                fn ($query) => $query->whereIn('status', PayoutDispute::RESOLVED_STATUSES)
            );
    }

    public function latestDisbursementProof(): HasOne
    {
        return $this->hasOne(PayoutProof::class, 'payout_id')
            ->ofMany(
                ['id' => 'max'],
                fn ($query) => $query->whereIn('proof_stage', [
                    PayoutProof::STAGE_DISBURSEMENT,
                    PayoutProof::STAGE_REDISBURSEMENT,
                ])
            );
    }
}
