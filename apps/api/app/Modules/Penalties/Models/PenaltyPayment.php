<?php

namespace App\Modules\Penalties\Models;

use App\Modules\CashAdvances\Models\CashAdvance;
use App\Modules\Reimbursements\Models\Reimbursement;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Append-only ledger recording monetary penalty settlements (e.g., reimbursement_deduction).
 */
class PenaltyPayment extends Model
{
    public const METHOD_REIMBURSEMENT_DEDUCTION = 'reimbursement_deduction';
    public const METHOD_MAYA = 'maya';
    public const METHOD_GCASH = 'gcash';
    public const METHOD_BANK_TRANSFER = 'bank_transfer';

    protected $table = 'penalty_payments';

    protected $fillable = [
        'cash_advance_id',
        'user_id',
        'reimbursement_id',
        'penalty_settlement_id',
        'amount',
        'payment_method',
        'reference_number',
        'payment_date',
        'recorded_by',
        'notes',
    ];

    protected $casts = [
        'cash_advance_id' => 'integer',
        'user_id' => 'integer',
        'reimbursement_id' => 'integer',
        'penalty_settlement_id' => 'integer',
        'recorded_by' => 'integer',
        'amount' => 'decimal:2',
        'payment_date' => 'date',
    ];

    /**
     * Enforce append-only immutability on penalty payment ledger rows.
     */
    protected static function booted(): void
    {
        static::updating(function () {
            throw new \RuntimeException('Immutable breach: updating penalty_payments records is strictly prohibited.');
        });

        static::deleting(function () {
            throw new \RuntimeException('Immutable breach: deleting penalty_payments records is strictly prohibited.');
        });
    }

    public function cashAdvance()
    {
        return $this->belongsTo(CashAdvance::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function reimbursement()
    {
        return $this->belongsTo(Reimbursement::class);
    }

    public function recorder()
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function settlement()
    {
        return $this->belongsTo(PenaltySettlement::class, 'penalty_settlement_id');
    }
}
