<?php

namespace App\Modules\Reimbursements\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PayoutDispute extends Model
{
    public const STATUS_OPEN = 'open';
    public const STATUS_AWAITING_OFFICIAL_PDF = 'awaiting_official_pdf';
    public const STATUS_RESOLVED_REDISBURSED = 'resolved_redisbursed';
    public const STATUS_RESOLVED_FEE_ONLY = 'resolved_fee_only';
    public const STATUS_RESOLVED_CONFIRMED = 'resolved_confirmed';
    public const STATUS_RESOLVED_TAMPERED = 'resolved_tampered';

    public const REASON_NOT_CREDITED = 'not_credited';
    public const REASON_WRONG_ACCOUNT = 'wrong_account';
    public const REASON_WRONG_AMOUNT = 'wrong_amount';

    /**
     * @var array<int, string>
     */
    public const REASON_CATEGORIES = [
        self::REASON_NOT_CREDITED,
        self::REASON_WRONG_ACCOUNT,
        self::REASON_WRONG_AMOUNT,
    ];

    /**
     * @var array<string, string>
     */
    public const REASON_LABELS = [
        self::REASON_NOT_CREDITED => 'Not Credited',
        self::REASON_WRONG_ACCOUNT => 'Wrong Account',
        self::REASON_WRONG_AMOUNT => 'Wrong Amount',
    ];

    /**
     * @var array<int, string>
     */
    public const ACTIVE_STATUSES = [
        self::STATUS_OPEN,
        self::STATUS_AWAITING_OFFICIAL_PDF,
    ];

    /**
     * @var array<int, string>
     */
    public const RESOLVED_STATUSES = [
        self::STATUS_RESOLVED_REDISBURSED,
        self::STATUS_RESOLVED_FEE_ONLY,
        self::STATUS_RESOLVED_CONFIRMED,
        self::STATUS_RESOLVED_TAMPERED,
    ];

    protected $table = 'payout_disputes';

    protected $fillable = [
        'payout_id',
        'cash_advance_id',
        'opened_by',
        'initial_proof_id',
        'official_pdf_proof_id',
        'reason_category',
        'actual_amount_received',
        'reason',
        'status',
        'decided_by',
        'resolution_notes',
        'difference_amount',
        'decided_at',
    ];

    protected $casts = [
        'payout_id' => 'integer',
        'cash_advance_id' => 'integer',
        'opened_by' => 'integer',
        'initial_proof_id' => 'integer',
        'official_pdf_proof_id' => 'integer',
        'actual_amount_received' => 'decimal:2',
        'decided_by' => 'integer',
        'difference_amount' => 'decimal:2',
        'decided_at' => 'datetime',
    ];

    public static function labelForCategory(?string $category): ?string
    {
        if ($category === null || $category === '') {
            return null;
        }

        return self::REASON_LABELS[$category] ?? $category;
    }

    public function payout(): BelongsTo
    {
        return $this->belongsTo(Payout::class, 'payout_id');
    }

    public function cashAdvance(): BelongsTo
    {
        return $this->belongsTo(\App\Modules\CashAdvances\Models\CashAdvance::class, 'cash_advance_id');
    }

    public function opener(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by');
    }

    public function initialProof(): BelongsTo
    {
        return $this->belongsTo(PayoutProof::class, 'initial_proof_id');
    }

    public function officialPdfProof(): BelongsTo
    {
        return $this->belongsTo(PayoutProof::class, 'official_pdf_proof_id');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
