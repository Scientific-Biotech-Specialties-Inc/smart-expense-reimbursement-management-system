<?php

namespace App\Modules\Reimbursements\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Append-only forensic evidence record for reimbursement payout uploads and dispute proofs.
 */
class PayoutProof extends Model
{
    public const ROLE_FINANCE = 'finance';
    public const ROLE_EMPLOYEE = 'employee';

    public const STAGE_DISBURSEMENT = 'disbursement';
    public const STAGE_DISPUTE_INITIAL = 'dispute_initial';
    public const STAGE_DISPUTE_OFFICIAL_PDF = 'dispute_official_pdf';
    public const STAGE_REDISBURSEMENT = 'redisbursement';

    public const METADATA_PASSED = 'passed';
    public const METADATA_CLEAN_NO_EXIF = 'clean_no_exif';
    public const METADATA_FAILED_TAMPER = 'failed_tamper';

    public const MATCH_PENDING = 'pending';
    public const MATCH_PASSED = 'passed';
    public const MATCH_NEEDS_OVERRIDE = 'needs_override';
    public const MATCH_FAILED_HARD = 'failed_hard';
    public const MATCH_OVERRIDDEN = 'overridden';
    public const MATCH_VERIFICATION_ERROR = 'verification_error';

    /**
     * Columns permitted to change during async OCR callback, masking, or audited override.
     *
     * @var array<int, string>
     */
    private const MUTABLE_CALLBACK_COLUMNS = [
        'payout_id',
        'content_match_status',
        'extracted_fields_json',
        'reference_number',
        'masked_file_path',
        'override_by',
        'override_reason',
    ];

    /**
     * Write-once columns that cannot be overwritten once populated.
     *
     * @var array<int, string>
     */
    private const WRITE_ONCE_COLUMNS = [
        'payout_id',
        'reference_number',
        'masked_file_path',
        'override_by',
        'override_reason',
    ];

    /**
     * Allowed state transitions for content_match_status.
     *
     * @var array<string, array<int, string>>
     */
    private const ALLOWED_MATCH_TRANSITIONS = [
        self::MATCH_PENDING => [
            self::MATCH_PASSED,
            self::MATCH_NEEDS_OVERRIDE,
            self::MATCH_FAILED_HARD,
            self::MATCH_VERIFICATION_ERROR,
        ],
        self::MATCH_NEEDS_OVERRIDE => [
            self::MATCH_OVERRIDDEN,
        ],
        self::MATCH_VERIFICATION_ERROR => [
            self::MATCH_PENDING,
        ],
        self::MATCH_PASSED => [
            self::MATCH_VERIFICATION_ERROR,
        ],
        self::MATCH_FAILED_HARD => [],
        self::MATCH_OVERRIDDEN => [
            self::MATCH_VERIFICATION_ERROR,
        ],
    ];

    protected $table = 'payout_proofs';

    public $timestamps = false;

    protected $fillable = [
        'reimbursement_id',
        'cash_advance_id',
        'payout_id',
        'uploaded_by',
        'uploader_role',
        'proof_stage',
        'file_path',
        'masked_file_path',
        'mime_type',
        'file_hash',
        'reference_number',
        'metadata_status',
        'metadata_flags_json',
        'content_match_status',
        'extracted_fields_json',
        'override_by',
        'override_reason',
        'created_at',
    ];

    protected $casts = [
        'reimbursement_id' => 'integer',
        'cash_advance_id' => 'integer',
        'payout_id' => 'integer',
        'uploaded_by' => 'integer',
        'override_by' => 'integer',
        'metadata_flags_json' => 'array',
        'extracted_fields_json' => 'array',
        'created_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $proof): void {
            $proof->created_at ??= now();
        });

        static::updating(function (self $proof): void {
            $disallowed = array_diff(
                array_keys($proof->getDirty()),
                self::MUTABLE_CALLBACK_COLUMNS
            );

            if ($disallowed !== []) {
                throw new \RuntimeException(
                    'Immutable evidence columns on PayoutProof cannot be modified: ' . implode(', ', $disallowed)
                );
            }

            if ($proof->isDirty('content_match_status')) {
                $from = (string) $proof->getOriginal('content_match_status');
                $to = (string) $proof->content_match_status;
                $allowedTargets = self::ALLOWED_MATCH_TRANSITIONS[$from] ?? [];

                if (!in_array($to, $allowedTargets, true)) {
                    throw new \RuntimeException(
                        "Invalid PayoutProof content_match_status transition from '{$from}' to '{$to}'."
                    );
                }

                if (
                    in_array($from, [self::MATCH_PASSED, self::MATCH_OVERRIDDEN], true)
                    && $to === self::MATCH_VERIFICATION_ERROR
                    && !empty($proof->getOriginal('masked_file_path'))
                ) {
                    throw new \RuntimeException(
                        "Invalid PayoutProof content_match_status transition from '{$from}' to '{$to}' after masked proof generation."
                    );
                }
            }

            foreach (self::WRITE_ONCE_COLUMNS as $column) {
                if ($proof->isDirty($column)) {
                    $original = $proof->getOriginal($column);
                    if ($original !== null && $original !== '') {
                        throw new \RuntimeException(
                            "Immutable PayoutProof column '{$column}' is write-once and cannot be overwritten once set."
                        );
                    }
                }
            }

            if (
                $proof->isDirty(['override_by', 'override_reason'])
                && $proof->content_match_status !== self::MATCH_OVERRIDDEN
            ) {
                throw new \RuntimeException(
                    'PayoutProof override_by and override_reason may only be set when content_match_status is overridden.'
                );
            }
        });

        static::deleting(function (): void {
            throw new \RuntimeException('PayoutProof records are immutable and cannot be deleted.');
        });
    }

    public function reimbursement(): BelongsTo
    {
        return $this->belongsTo(Reimbursement::class, 'reimbursement_id');
    }

    public function cashAdvance(): BelongsTo
    {
        return $this->belongsTo(\App\Modules\CashAdvances\Models\CashAdvance::class, 'cash_advance_id');
    }

    public function payout(): BelongsTo
    {
        return $this->belongsTo(Payout::class, 'payout_id');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function overrider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'override_by');
    }
}
