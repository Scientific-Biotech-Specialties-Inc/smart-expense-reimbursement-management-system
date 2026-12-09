<?php

namespace App\Modules\Penalties\Models;

use App\Modules\CashAdvances\Models\CashAdvance;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PenaltySettlement extends Model
{
    public const STATUS_DRAFT = 'draft';
    public const STATUS_PENDING_VERIFICATION = 'pending_verification';
    public const STATUS_VERIFIED = 'verified';
    public const STATUS_REJECTED = 'rejected';

    public const MATCH_PENDING = 'pending';
    public const MATCH_EXTRACTED = 'extracted';
    public const MATCH_MATCHED = 'matched';
    public const MATCH_FLAGGED = 'flagged';
    public const MATCH_VERIFICATION_ERROR = 'verification_error';

    protected $table = 'penalty_settlements';

    protected $fillable = [
        'settlement_reference',
        'transfer_note_code',
        'cash_advance_id',
        'user_id',
        'company_payment_account_id',
        'payment_method',
        'payment_provider',
        'recipient_account_name',
        'recipient_account_number',
        'amount_paid',
        'payment_date',
        'reference_number',
        'proof_file_path',
        'proof_mime_type',
        'proof_file_hash',
        'metadata_status',
        'metadata_flags_json',
        'content_match_status',
        'extracted_fields_json',
        'status',
        'reviewed_by',
        'reviewed_at',
        'rejection_reason',
        'penalty_payment_id',
    ];

    protected $casts = [
        'cash_advance_id' => 'integer',
        'user_id' => 'integer',
        'company_payment_account_id' => 'integer',
        'reviewed_by' => 'integer',
        'penalty_payment_id' => 'integer',
        'amount_paid' => 'decimal:2',
        'payment_date' => 'date',
        'metadata_flags_json' => 'array',
        'extracted_fields_json' => 'array',
        'reviewed_at' => 'datetime',
    ];

    /**
     * Derive deterministic transfer note code (e.g., PEN-2026-00007) for a cash advance.
     */
    public static function deriveTransferNote(CashAdvance $advance): string
    {
        $year = $advance->created_at ? $advance->created_at->format('Y') : date('Y');

        return 'PEN-' . $year . '-' . str_pad((string) $advance->id, 5, '0', STR_PAD_LEFT);
    }

    public function cashAdvance(): BelongsTo
    {
        return $this->belongsTo(CashAdvance::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function companyPaymentAccount(): BelongsTo
    {
        return $this->belongsTo(CompanyPaymentAccount::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function penaltyPayment(): BelongsTo
    {
        return $this->belongsTo(PenaltyPayment::class);
    }
}
