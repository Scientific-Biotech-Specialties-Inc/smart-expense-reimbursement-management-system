<?php

namespace Tests\Feature;

use App\Modules\Reimbursements\Models\Payout;
use App\Modules\Reimbursements\Models\PayoutDispute;
use App\Modules\Reimbursements\Models\PayoutProof;
use App\Modules\Reimbursements\Models\Reimbursement;
use App\Modules\Users\Models\User;
use App\Modules\Users\Models\UserPayoutAccount;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PayoutSchemaTest extends TestCase
{
    use RefreshDatabase;

    private User $employee;
    private User $finance;
    private User $reviewer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->employee = User::create([
            'auth_id' => 501,
            'name' => 'Juan Dela Cruz',
            'email' => 'juan.schema@sbsi.com',
            'role' => 'employee',
            'department' => 'Operations',
            'grade' => 'L2',
        ]);

        $this->finance = User::create([
            'auth_id' => 502,
            'name' => 'Maria Finance',
            'email' => 'maria.finance@sbsi.com',
            'role' => 'admin',
            'department' => 'accounting',
            'grade' => 'L4',
        ]);

        $this->reviewer = User::create([
            'auth_id' => 503,
            'name' => 'Jose Reviewer',
            'email' => 'jose.reviewer@sbsi.com',
            'role' => 'admin',
            'department' => 'accounting',
            'grade' => 'L5',
        ]);
    }

    private function createReimbursement(array $overrides = []): Reimbursement
    {
        return Reimbursement::create(array_merge([
            'user_id' => $this->employee->id,
            'description' => 'Field Travel Expense',
            'amount' => 1500.00,
            'penalty_deduction_amount' => 0.00,
            'net_payout_amount' => 1500.00,
            'date' => '2026-12-08',
            'status' => 'approved',
            'submitted_by_name' => $this->employee->name,
            'approved_by' => $this->finance->name,
            'approved_at' => now(),
        ], $overrides));
    }

    private function createPayout(Reimbursement $reimbursement, array $overrides = []): Payout
    {
        return Payout::create(array_merge([
            'reimbursement_id' => $reimbursement->id,
            'request_date' => '2026-12-08',
            'approved_at' => now(),
            'granted_at' => now(),
            'approved_by' => $this->finance->name,
            'granted_by' => $this->finance->name,
            'payout_method' => 'E-wallet',
            'amount' => 1500.00,
            'gross_amount' => 1500.00,
            'penalty_deduction_amount' => 0.00,
        ], $overrides));
    }

    public function test_reimbursements_persists_payout_snapshot_columns_and_payout_account_relation(): void
    {
        $account = UserPayoutAccount::create([
            'user_id' => $this->employee->id,
            'channel_type' => 'ewallet',
            'provider_name' => 'GCash',
            'account_name' => 'Juan Dela Cruz',
            'account_number_encrypted' => '09171234567',
            'account_last4' => '4567',
            'is_default' => true,
        ]);

        $reimbursement = $this->createReimbursement([
            'payout_account_id' => $account->id,
            'payout_channel_type' => 'ewallet',
            'payout_provider' => 'GCash',
            'payout_account_name' => 'Juan Dela Cruz',
            'payout_account_last4' => '4567',
        ]);

        $this->assertDatabaseHas('reimbursements', [
            'id' => $reimbursement->id,
            'payout_account_id' => $account->id,
            'payout_channel_type' => 'ewallet',
            'payout_provider' => 'GCash',
            'payout_account_name' => 'Juan Dela Cruz',
            'payout_account_last4' => '4567',
        ]);

        // Historical snapshot remains traceable even after the saved payout account is soft-deleted
        $account->delete();

        $fresh = Reimbursement::with('payoutAccount')->findOrFail($reimbursement->id);
        $this->assertNotNull($fresh->payoutAccount);
        $this->assertSame($account->id, $fresh->payoutAccount->id);
        $this->assertSame('4567', $fresh->payout_account_last4);

        $hasFk = collect(Schema::getForeignKeys('reimbursements'))
            ->contains(fn (array $fk) => ($fk['columns'] ?? []) === ['payout_account_id']
                && ($fk['foreign_table'] ?? null) === 'user_payout_accounts');
        $this->assertTrue($hasFk);
    }

    public function test_payouts_persists_verification_and_timer_columns_with_defaults(): void
    {
        $reimbursement = $this->createReimbursement();

        $defaultPayout = $this->createPayout($reimbursement);
        $defaultPayout->refresh();

        $this->assertSame(Payout::STATUS_PENDING_PROOF, $defaultPayout->status);

        $disbursedAt = now();
        $dueAt = now()->addDays(3);
        $pausedAt = now()->addDay();
        $confirmedAt = now()->addDays(2);
        $day1SentAt = now()->addDay();
        $day3SentAt = now()->addDays(3);

        $defaultPayout->update([
            'status' => Payout::STATUS_DISPUTED,
            'disbursed_at' => $disbursedAt,
            'response_due_at' => $dueAt,
            'timer_paused_at' => $pausedAt,
            'remaining_business_seconds' => 172800,
            'confirmed_at' => $confirmedAt,
            'day1_reminder_sent_at' => $day1SentAt,
            'day3_reminder_sent_at' => $day3SentAt,
        ]);

        $fresh = Payout::findOrFail($defaultPayout->id);

        $this->assertSame(Payout::STATUS_DISPUTED, $fresh->status);
        $this->assertInstanceOf(CarbonInterface::class, $fresh->disbursed_at);
        $this->assertInstanceOf(CarbonInterface::class, $fresh->response_due_at);
        $this->assertInstanceOf(CarbonInterface::class, $fresh->timer_paused_at);
        $this->assertSame(172800, $fresh->remaining_business_seconds);
        $this->assertInstanceOf(CarbonInterface::class, $fresh->confirmed_at);
        $this->assertInstanceOf(CarbonInterface::class, $fresh->day1_reminder_sent_at);
        $this->assertInstanceOf(CarbonInterface::class, $fresh->day3_reminder_sent_at);
    }

    public function test_migration_backfills_existing_payout_rows_based_on_acknowledged_at(): void
    {
        $migration2 = require app_path('Modules/Reimbursements/Database/Migrations/2026_12_09_000002_create_payout_proofs_and_disputes_tables.php');
        $migration1 = require app_path('Modules/Reimbursements/Database/Migrations/2026_12_09_000001_add_payout_destination_and_verification_columns.php');

        $migration2->down();
        $migration1->down();

        $this->assertFalse(Schema::hasColumn('payouts', 'status'));

        $acknowledgedClaim = $this->createReimbursement(['description' => 'Historical Ack']);
        $unacknowledgedClaim = $this->createReimbursement(['description' => 'Historical Unack']);

        $ackPayoutId = DB::table('payouts')->insertGetId([
            'reimbursement_id' => $acknowledgedClaim->id,
            'amount' => 1500.00,
            'gross_amount' => 1500.00,
            'penalty_deduction_amount' => 0.00,
            'payout_method' => 'Cash',
            'granted_at' => now(),
            'acknowledged_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $unackPayoutId = DB::table('payouts')->insertGetId([
            'reimbursement_id' => $unacknowledgedClaim->id,
            'amount' => 1500.00,
            'gross_amount' => 1500.00,
            'penalty_deduction_amount' => 0.00,
            'payout_method' => 'Cash',
            'granted_at' => now(),
            'acknowledged_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $migration1->up();
        $migration2->up();

        $this->assertDatabaseHas('payouts', [
            'id' => $ackPayoutId,
            'status' => Payout::STATUS_CONFIRMED,
        ]);

        $this->assertDatabaseHas('payouts', [
            'id' => $unackPayoutId,
            'status' => Payout::STATUS_DISBURSED,
        ]);
    }

    public function test_payout_proof_rejects_delete_and_immutable_updates_while_allowing_controlled_callback_updates(): void
    {
        $reimbursement = $this->createReimbursement();
        $payout = $this->createPayout($reimbursement);

        $proof = PayoutProof::create([
            'payout_id' => $payout->id,
            'uploaded_by' => $this->finance->id,
            'uploader_role' => PayoutProof::ROLE_FINANCE,
            'proof_stage' => PayoutProof::STAGE_DISBURSEMENT,
            'file_path' => "payout-proofs/raw/{$payout->id}/receipt.png",
            'mime_type' => 'image/png',
            'file_hash' => hash('sha256', 'proof-evidence-bytes'),
            'metadata_status' => PayoutProof::METADATA_CLEAN_NO_EXIF,
            'metadata_flags_json' => ['software' => null, 'exif_present' => false],
            'content_match_status' => PayoutProof::MATCH_PENDING,
        ]);

        $this->assertNotNull($proof->created_at);
        $this->assertSame(['software' => null, 'exif_present' => false], $proof->metadata_flags_json);

        // 1. Delete is strictly forbidden
        $this->assertThrowsRuntimeException(
            fn () => $proof->delete(),
            'immutable'
        );

        $this->assertDatabaseHas('payout_proofs', ['id' => $proof->id]);

        // 2. Immutable evidence columns reject updates
        $immutableAttempts = [
            ['file_path' => 'payout-proofs/raw/tampered.png'],
            ['file_hash' => str_repeat('0', 64)],
            ['mime_type' => 'application/pdf'],
            ['uploaded_by' => $this->employee->id],
            ['uploader_role' => PayoutProof::ROLE_EMPLOYEE],
            ['payout_id' => $payout->id + 999],
            ['proof_stage' => PayoutProof::STAGE_REDISBURSEMENT],
            ['metadata_status' => PayoutProof::METADATA_PASSED],
            ['metadata_flags_json' => ['tampered' => true]],
        ];

        foreach ($immutableAttempts as $dirtyPayload) {
            $freshProof = PayoutProof::findOrFail($proof->id);
            $this->assertThrowsRuntimeException(
                fn () => $freshProof->update($dirtyPayload),
                'immutable'
            );
        }

        // 3. Controlled async callback & override fields are permitted
        $freshProof = PayoutProof::findOrFail($proof->id);
        $freshProof->update([
            'content_match_status' => PayoutProof::MATCH_NEEDS_OVERRIDE,
            'extracted_fields_json' => [
                'amount' => 1500.00,
                'recipient_name' => 'J*** D***',
                'confidence' => 0.78,
            ],
            'reference_number' => 'GCASH-REF-998877',
        ]);

        $freshProof->update([
            'content_match_status' => PayoutProof::MATCH_OVERRIDDEN,
            'masked_file_path' => "payout-proofs/masked/{$payout->id}/receipt_masked.png",
            'override_by' => $this->reviewer->id,
            'override_reason' => 'Recipient name matches bank masked initials and account last4 verified.',
        ]);

        $updated = PayoutProof::with(['payout', 'uploader', 'overrider'])->findOrFail($proof->id);
        $this->assertSame(PayoutProof::MATCH_OVERRIDDEN, $updated->content_match_status);
        $this->assertSame('GCASH-REF-998877', $updated->reference_number);
        $this->assertSame("payout-proofs/masked/{$payout->id}/receipt_masked.png", $updated->masked_file_path);
        $this->assertSame(1500, $updated->extracted_fields_json['amount']);
        $this->assertSame($payout->id, $updated->payout->id);
        $this->assertSame($this->finance->id, $updated->uploader->id);
        $this->assertSame($this->reviewer->id, $updated->overrider->id);
    }

    public function test_payout_proof_enforces_status_transitions_override_coupling_and_write_once_columns(): void
    {
        $reimbursement = $this->createReimbursement();
        $payout = $this->createPayout($reimbursement);

        // 1. failed_hard is terminal and cannot transition to overridden (or any other status)
        $failedHardProof = PayoutProof::create([
            'payout_id' => $payout->id,
            'uploaded_by' => $this->finance->id,
            'uploader_role' => PayoutProof::ROLE_FINANCE,
            'proof_stage' => PayoutProof::STAGE_DISBURSEMENT,
            'file_path' => "payout-proofs/raw/{$payout->id}/failed_hard.png",
            'mime_type' => 'image/png',
            'file_hash' => hash('sha256', 'failed-hard-proof'),
            'metadata_status' => PayoutProof::METADATA_CLEAN_NO_EXIF,
            'content_match_status' => PayoutProof::MATCH_FAILED_HARD,
        ]);

        $this->assertThrowsRuntimeException(
            fn () => $failedHardProof->update([
                'content_match_status' => PayoutProof::MATCH_OVERRIDDEN,
                'override_by' => $this->reviewer->id,
                'override_reason' => 'Attempting disallowed override on failed_hard proof.',
            ]),
            'transition'
        );

        // 2. override_by / override_reason cannot be set unless content_match_status is overridden
        $needsOverrideProof = PayoutProof::create([
            'payout_id' => $payout->id,
            'uploaded_by' => $this->finance->id,
            'uploader_role' => PayoutProof::ROLE_FINANCE,
            'proof_stage' => PayoutProof::STAGE_DISBURSEMENT,
            'file_path' => "payout-proofs/raw/{$payout->id}/needs_override.png",
            'mime_type' => 'image/png',
            'file_hash' => hash('sha256', 'needs-override-proof'),
            'metadata_status' => PayoutProof::METADATA_CLEAN_NO_EXIF,
            'content_match_status' => PayoutProof::MATCH_NEEDS_OVERRIDE,
        ]);

        foreach ([
            ['override_by' => $this->reviewer->id],
            ['override_reason' => 'Setting override reason without overridden status.'],
        ] as $invalidOverridePayload) {
            $fresh = PayoutProof::findOrFail($needsOverrideProof->id);
            $this->assertThrowsRuntimeException(
                fn () => $fresh->update($invalidOverridePayload),
                'overridden'
            );
        }

        // Valid transition: needs_override -> overridden with override metadata
        $needsOverrideProof->refresh();
        $needsOverrideProof->update([
            'content_match_status' => PayoutProof::MATCH_OVERRIDDEN,
            'override_by' => $this->reviewer->id,
            'override_reason' => 'Verified masked recipient initials against employee profile.',
            'reference_number' => 'REF-WRITE-ONCE-001',
            'masked_file_path' => "payout-proofs/masked/{$payout->id}/needs_override_masked.png",
        ]);

        // 3. Terminal overridden cannot transition back, and write-once fields cannot be overwritten
        $this->assertThrowsRuntimeException(
            fn () => $needsOverrideProof->update(['content_match_status' => PayoutProof::MATCH_PASSED]),
            'transition'
        );

        foreach ([
            ['override_by' => $this->finance->id],
            ['override_reason' => 'Attempting to rewrite audit justification after the fact.'],
            ['reference_number' => 'REF-WRITE-ONCE-002'],
            ['masked_file_path' => "payout-proofs/masked/{$payout->id}/rewritten.png"],
        ] as $overwritePayload) {
            $fresh = PayoutProof::findOrFail($needsOverrideProof->id);
            $this->assertThrowsRuntimeException(
                fn () => $fresh->update($overwritePayload),
                'write-once'
            );
        }

        // 4. pending -> overridden directly is disallowed; verification_error -> pending retry is allowed
        $pendingProof = PayoutProof::create([
            'payout_id' => $payout->id,
            'uploaded_by' => $this->finance->id,
            'uploader_role' => PayoutProof::ROLE_FINANCE,
            'proof_stage' => PayoutProof::STAGE_DISBURSEMENT,
            'file_path' => "payout-proofs/raw/{$payout->id}/retryable.png",
            'mime_type' => 'image/png',
            'file_hash' => hash('sha256', 'retryable-proof'),
            'metadata_status' => PayoutProof::METADATA_CLEAN_NO_EXIF,
            'content_match_status' => PayoutProof::MATCH_PENDING,
        ]);

        $this->assertThrowsRuntimeException(
            fn () => $pendingProof->update([
                'content_match_status' => PayoutProof::MATCH_OVERRIDDEN,
                'override_by' => $this->reviewer->id,
                'override_reason' => 'Skipping needs_override straight to overridden.',
            ]),
            'transition'
        );

        $pendingProof->refresh();
        $pendingProof->update(['content_match_status' => PayoutProof::MATCH_VERIFICATION_ERROR]);
        $pendingProof->update(['content_match_status' => PayoutProof::MATCH_PENDING]);
        $pendingProof->update(['content_match_status' => PayoutProof::MATCH_PASSED]);
        $this->assertSame(PayoutProof::MATCH_PASSED, $pendingProof->fresh()->content_match_status);

        // Terminal passed cannot transition to another status
        $this->assertThrowsRuntimeException(
            fn () => $pendingProof->fresh()->update(['content_match_status' => PayoutProof::MATCH_FAILED_HARD]),
            'transition'
        );
    }

    private function assertThrowsRuntimeException(callable $callback, string $expectedMessageFragment): void
    {
        $caught = null;

        try {
            $callback();
        } catch (\RuntimeException $e) {
            if ($e instanceof \PHPUnit\Framework\AssertionFailedError) {
                throw $e;
            }
            $caught = $e;
        }

        $this->assertInstanceOf(\RuntimeException::class, $caught);
        $this->assertStringContainsString(
            strtolower($expectedMessageFragment),
            strtolower($caught->getMessage())
        );
    }

    public function test_payout_disputes_and_payout_latest_relations_resolve_accurately(): void
    {
        $reimbursement = $this->createReimbursement();
        $payout = $this->createPayout($reimbursement, ['status' => Payout::STATUS_DISPUTED]);

        $disbursementProof = PayoutProof::create([
            'payout_id' => $payout->id,
            'uploaded_by' => $this->finance->id,
            'uploader_role' => PayoutProof::ROLE_FINANCE,
            'proof_stage' => PayoutProof::STAGE_DISBURSEMENT,
            'file_path' => "payout-proofs/raw/{$payout->id}/initial_disbursement.pdf",
            'masked_file_path' => "payout-proofs/masked/{$payout->id}/initial_disbursement.pdf",
            'mime_type' => 'application/pdf',
            'file_hash' => hash('sha256', 'disbursement-pdf'),
            'reference_number' => 'BPI-REF-1001',
            'metadata_status' => PayoutProof::METADATA_PASSED,
            'content_match_status' => PayoutProof::MATCH_PASSED,
        ]);

        $initialProof = PayoutProof::create([
            'payout_id' => $payout->id,
            'uploaded_by' => $this->employee->id,
            'uploader_role' => PayoutProof::ROLE_EMPLOYEE,
            'proof_stage' => PayoutProof::STAGE_DISPUTE_INITIAL,
            'file_path' => "payout-proofs/raw/{$payout->id}/employee_screenshot.png",
            'mime_type' => 'image/png',
            'file_hash' => hash('sha256', 'employee-screenshot'),
            'metadata_status' => PayoutProof::METADATA_CLEAN_NO_EXIF,
            'content_match_status' => PayoutProof::MATCH_PENDING,
        ]);

        $officialPdfProof = PayoutProof::create([
            'payout_id' => $payout->id,
            'uploaded_by' => $this->employee->id,
            'uploader_role' => PayoutProof::ROLE_EMPLOYEE,
            'proof_stage' => PayoutProof::STAGE_DISPUTE_OFFICIAL_PDF,
            'file_path' => "payout-proofs/raw/{$payout->id}/bank_statement.pdf",
            'mime_type' => 'application/pdf',
            'file_hash' => hash('sha256', 'official-statement-pdf'),
            'metadata_status' => PayoutProof::METADATA_PASSED,
            'content_match_status' => PayoutProof::MATCH_PENDING,
        ]);

        $dispute = PayoutDispute::create([
            'payout_id' => $payout->id,
            'opened_by' => $this->employee->id,
            'initial_proof_id' => $initialProof->id,
            'official_pdf_proof_id' => $officialPdfProof->id,
            'reason' => 'Funds did not arrive in my GCash wallet after 24 hours.',
            'status' => PayoutDispute::STATUS_AWAITING_OFFICIAL_PDF,
            'difference_amount' => 500.00,
        ]);

        $loadedDispute = PayoutDispute::with([
            'payout',
            'opener',
            'initialProof',
            'officialPdfProof',
            'decider',
        ])->findOrFail($dispute->id);

        $this->assertSame($payout->id, $loadedDispute->payout->id);
        $this->assertSame($this->employee->id, $loadedDispute->opener->id);
        $this->assertSame($initialProof->id, $loadedDispute->initialProof->id);
        $this->assertSame($officialPdfProof->id, $loadedDispute->officialPdfProof->id);
        $this->assertNull($loadedDispute->decider);
        $this->assertSame('500.00', $loadedDispute->difference_amount);

        // latestDisbursementProof ignores employee dispute proofs and activeDispute picks the open/awaiting dispute
        $loadedPayout = Payout::with(['proofs', 'disputes', 'activeDispute', 'latestDisbursementProof'])
            ->findOrFail($payout->id);

        $this->assertCount(3, $loadedPayout->proofs);
        $this->assertCount(1, $loadedPayout->disputes);
        $this->assertSame($disbursementProof->id, $loadedPayout->latestDisbursementProof?->id);
        $this->assertSame($dispute->id, $loadedPayout->activeDispute?->id);

        // Resolving the dispute clears activeDispute while redisbursement updates latestDisbursementProof
        $dispute->update([
            'status' => PayoutDispute::STATUS_RESOLVED_REDISBURSED,
            'decided_by' => $this->reviewer->id,
            'resolution_notes' => 'Verified short transfer; re-disbursed PHP 500.00 difference.',
            'decided_at' => now(),
        ]);

        $redisbursementProof = PayoutProof::create([
            'payout_id' => $payout->id,
            'uploaded_by' => $this->reviewer->id,
            'uploader_role' => PayoutProof::ROLE_FINANCE,
            'proof_stage' => PayoutProof::STAGE_REDISBURSEMENT,
            'file_path' => "payout-proofs/raw/{$payout->id}/redisbursement.pdf",
            'masked_file_path' => "payout-proofs/masked/{$payout->id}/redisbursement.pdf",
            'mime_type' => 'application/pdf',
            'file_hash' => hash('sha256', 'redisbursement-pdf'),
            'reference_number' => 'BPI-REF-1002',
            'metadata_status' => PayoutProof::METADATA_PASSED,
            'content_match_status' => PayoutProof::MATCH_PASSED,
        ]);

        $reloadedPayout = Payout::with(['activeDispute', 'latestDisbursementProof'])->findOrFail($payout->id);
        $this->assertNull($reloadedPayout->activeDispute);
        $this->assertSame($redisbursementProof->id, $reloadedPayout->latestDisbursementProof?->id);

        $dispute->refresh();
        $this->assertSame($this->reviewer->id, $dispute->decider?->id);
        $this->assertInstanceOf(CarbonInterface::class, $dispute->decided_at);
    }
}
