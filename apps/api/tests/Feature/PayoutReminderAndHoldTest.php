<?php

namespace Tests\Feature;

use App\Modules\AuditLogs\Models\AuditLog;
use App\Modules\Notifications\Models\EmailLog;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Penalties\Models\PenaltyStrike;
use App\Modules\Penalties\Services\PenaltyStrikeService;
use App\Modules\Reimbursements\Models\ExpenseCategory;
use App\Modules\Reimbursements\Models\Payout;
use App\Modules\Reimbursements\Models\Receipt;
use App\Modules\Reimbursements\Models\Reimbursement;
use App\Modules\Shared\Services\BusinessDayCalculator;
use App\Modules\Users\Models\User;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use ReflectionMethod;
use Tests\TestCase;

class PayoutReminderAndHoldTest extends TestCase
{
    use RefreshDatabase;

    private User $employee;
    private User $finance;
    private ExpenseCategory $category;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('supabase');
        Mail::fake();

        config([
            'queue.default' => 'sync',
            'serms_holidays.timezone' => 'Asia/Manila',
            'serms_holidays.dates' => ['2026-12-08', '2026-12-25'],
        ]);

        $this->employee = User::create([
            'auth_id' => 801,
            'name' => 'Juan Dela Cruz',
            'first_name' => 'Juan',
            'last_name' => 'Dela Cruz',
            'email' => 'juan.reminders@sbsi.com',
            'role' => 'employee',
            'department' => 'Operations',
            'grade' => 'L2',
        ]);

        $this->finance = User::create([
            'auth_id' => 802,
            'name' => 'Elena Finance',
            'first_name' => 'Elena',
            'last_name' => 'Finance',
            'email' => 'elena.reminders@sbsi.com',
            'role' => 'admin',
            'department' => 'accounting',
            'grade' => 'L4',
        ]);

        $this->category = ExpenseCategory::firstOrCreate(['name' => 'Meals']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function authHeaders(User $user): array
    {
        $token = $this->generateMockToken([
            'sub' => 'auth_' . $user->auth_id,
            'email' => $user->email,
            'role' => $user->role,
            'department' => $user->department,
            'first_name' => $user->first_name ?: 'User',
            'last_name' => $user->last_name ?: 'Test',
        ]);

        return [
            'Authorization' => 'Bearer ' . $token,
            'Accept' => 'application/json',
        ];
    }

    private function createClaimWithPayout(array $payoutOverrides = [], array $claimOverrides = []): array
    {
        $disbursedAtLocal = isset($payoutOverrides['disbursed_at'])
            ? Carbon::parse($payoutOverrides['disbursed_at'])->copy()->setTimezone('Asia/Manila')
            : Carbon::parse('2026-12-07 10:00:00', 'Asia/Manila');

        $disbursedAt = array_key_exists('disbursed_at', $payoutOverrides)
            ? ($payoutOverrides['disbursed_at'] ? Carbon::parse($payoutOverrides['disbursed_at'])->copy()->utc() : null)
            : $disbursedAtLocal->copy()->utc();

        $responseDueAt = array_key_exists('response_due_at', $payoutOverrides)
            ? ($payoutOverrides['response_due_at'] ? Carbon::parse($payoutOverrides['response_due_at'])->copy()->utc() : null)
            : app(BusinessDayCalculator::class)->addBusinessDays($disbursedAtLocal->copy(), 3)->utc();

        unset($payoutOverrides['disbursed_at'], $payoutOverrides['response_due_at']);

        $claim = Reimbursement::create(array_merge([
            'user_id' => $this->employee->id,
            'description' => 'Client Site Meal',
            'amount' => 1250.00,
            'penalty_deduction_amount' => 0.00,
            'net_payout_amount' => 1250.00,
            'date' => '2026-12-06',
            'status' => 'granted',
            'submitted_by_name' => $this->employee->name,
            'approved_by' => $this->finance->name,
            'approved_at' => $disbursedAtLocal->copy()->subHour()->utc(),
            'payout_channel_type' => 'bank',
            'payout_provider' => 'BPI',
            'payout_account_name' => $this->employee->name,
            'payout_account_last4' => '1234',
        ], $claimOverrides));

        $payout = Payout::create(array_merge([
            'reimbursement_id' => $claim->id,
            'request_date' => '2026-12-06',
            'approved_at' => $disbursedAtLocal->copy()->subHour()->utc(),
            'granted_at' => $disbursedAtLocal->copy()->subMinutes(10)->utc(),
            'approved_by' => $this->finance->name,
            'granted_by' => $this->finance->name,
            'payout_method' => 'Bank Transfer',
            'amount' => 1250.00,
            'gross_amount' => 1250.00,
            'penalty_deduction_amount' => 0.00,
            'status' => Payout::STATUS_DISBURSED,
            'disbursed_at' => $disbursedAt,
            'response_due_at' => $responseDueAt,
        ], $payoutOverrides));

        return [$claim, $payout];
    }

    public function test_business_day_reminders_are_idempotent_skip_non_business_days_and_format_medium_date_and_php(): void
    {
        // Mon Dec 7 10:00 PHT -> Dec 8 is PH holiday -> +3 business days = Fri Dec 11 10:00 PHT
        [, $payout] = $this->createClaimWithPayout();

        // 1. Holiday (Tue Dec 8 08:00 PHT) -> command skips cleanly
        Carbon::setTestNow(Carbon::parse('2026-12-08 08:00:00', 'Asia/Manila'));
        $this->artisan('payouts:process-reminders')->assertSuccessful();
        $this->assertNull($payout->fresh()->day1_reminder_sent_at);
        $this->assertSame(0, Notification::count());

        // 2. Business Day 1 (Wed Dec 9 08:00 PHT) -> sends PAYOUT_CONFIRM_REMINDER_DAY1 once
        Carbon::setTestNow(Carbon::parse('2026-12-09 08:00:00', 'Asia/Manila'));
        $this->artisan('payouts:process-reminders')->assertSuccessful();

        $payout->refresh();
        $this->assertNotNull($payout->day1_reminder_sent_at);
        $this->assertNull($payout->day3_reminder_sent_at);

        $day1Notif = Notification::where('user_id', $this->employee->id)
            ->where('type', NotificationService::PAYOUT_CONFIRM_REMINDER_DAY1)
            ->first();
        $this->assertNotNull($day1Notif);
        $this->assertStringContainsString('PHP 1,250.00', $day1Notif->message);
        $this->assertStringContainsString('Dec 11, 2026', $day1Notif->message);
        $this->assertDatabaseHas('email_logs', [
            'user_id' => $this->employee->id,
            'type' => NotificationService::PAYOUT_CONFIRM_REMINDER_DAY1,
            'status' => 'sent',
        ]);

        // Re-running on Business Day 1 and Business Day 2 does NOT duplicate Day 1
        Carbon::setTestNow(Carbon::parse('2026-12-09 09:00:00', 'Asia/Manila'));
        $this->artisan('payouts:process-reminders')->assertSuccessful();
        Carbon::setTestNow(Carbon::parse('2026-12-10 08:00:00', 'Asia/Manila'));
        $this->artisan('payouts:process-reminders')->assertSuccessful();

        $this->assertSame(
            1,
            Notification::where('type', NotificationService::PAYOUT_CONFIRM_REMINDER_DAY1)->count()
        );
        $this->assertNull($payout->fresh()->day3_reminder_sent_at);

        // 3. Business Day 3 (Fri Dec 11 08:00 PHT, due today) -> sends PAYOUT_CONFIRM_REMINDER_DAY3 once
        Carbon::setTestNow(Carbon::parse('2026-12-11 08:00:00', 'Asia/Manila'));
        $this->artisan('payouts:process-reminders')->assertSuccessful();

        $payout->refresh();
        $this->assertNotNull($payout->day3_reminder_sent_at);
        $this->assertSame(Payout::STATUS_DISBURSED, $payout->status);

        $day3Notif = Notification::where('user_id', $this->employee->id)
            ->where('type', NotificationService::PAYOUT_CONFIRM_REMINDER_DAY3)
            ->first();
        $this->assertNotNull($day3Notif);
        $this->assertStringContainsString('PHP 1,250.00', $day3Notif->message);
        $this->assertStringContainsString('Dec 11, 2026', $day3Notif->message);
        $this->assertDatabaseHas('email_logs', [
            'user_id' => $this->employee->id,
            'type' => NotificationService::PAYOUT_CONFIRM_REMINDER_DAY3,
            'status' => 'sent',
        ]);

        // Re-running on Day 3 or on weekend (Sat Dec 12) sends nothing extra
        Carbon::setTestNow(Carbon::parse('2026-12-11 09:00:00', 'Asia/Manila'));
        $this->artisan('payouts:process-reminders')->assertSuccessful();
        Carbon::setTestNow(Carbon::parse('2026-12-12 08:00:00', 'Asia/Manila'));
        $this->artisan('payouts:process-reminders')->assertSuccessful();

        $this->assertSame(
            1,
            Notification::where('type', NotificationService::PAYOUT_CONFIRM_REMINDER_DAY3)->count()
        );
        $this->assertSame(1, EmailLog::where('type', NotificationService::PAYOUT_CONFIRM_REMINDER_DAY1)->count());
        $this->assertSame(1, EmailLog::where('type', NotificationService::PAYOUT_CONFIRM_REMINDER_DAY3)->count());
    }

    public function test_day3_run_without_prior_day1_does_not_backfill_day1_on_rerun(): void
    {
        [, $payout] = $this->createClaimWithPayout();

        Carbon::setTestNow(Carbon::parse('2026-12-11 08:00:00', 'Asia/Manila'));
        $this->artisan('payouts:process-reminders')->assertSuccessful();
        $this->artisan('payouts:process-reminders')->assertSuccessful();

        $this->assertSame(0, Notification::where('type', NotificationService::PAYOUT_CONFIRM_REMINDER_DAY1)->count());
        $this->assertSame(1, Notification::where('type', NotificationService::PAYOUT_CONFIRM_REMINDER_DAY3)->count());
        $this->assertNotNull($payout->fresh()->day3_reminder_sent_at);
    }

    public function test_overdue_payout_triggers_hold_blocks_submissions_and_confirm_receipt_lifts_hold(): void
    {
        [$claim, $payout] = $this->createClaimWithPayout();

        // Past response_due_at (Fri Dec 11 10:00 -> Mon Dec 14 08:00 PHT)
        Carbon::setTestNow(Carbon::parse('2026-12-14 08:00:00', 'Asia/Manila'));
        $this->artisan('payouts:process-reminders')->assertSuccessful();

        $payout->refresh();
        $this->assertSame(Payout::STATUS_OVERDUE, $payout->status);

        $this->assertDatabaseHas('audit_logs', [
            'entity_type' => 'reimbursement',
            'entity_id' => $claim->id,
            'action_type' => 'PAYOUT_OVERDUE_HOLD',
        ]);

        $this->assertDatabaseHas('penalty_strikes', [
            'user_id' => $this->employee->id,
            'source_module' => 'reimbursement',
            'source_id' => $claim->id,
            'trigger_type' => 'rmb_unsigned_overdue',
            'status' => 'active',
        ]);

        // Re-running command is idempotent (does not duplicate audit log or strike)
        $this->artisan('payouts:process-reminders')->assertSuccessful();
        $this->assertSame(1, AuditLog::where('action_type', 'PAYOUT_OVERDUE_HOLD')->where('entity_id', $claim->id)->count());
        $this->assertSame(1, PenaltyStrike::where('user_id', $this->employee->id)->where('status', 'active')->count());

        // New Reimbursement & Cash Advance submissions are blocked with 403 PENALTY_HOLD_ACTIVE
        $receipt = Receipt::create([
            'uploaded_by' => $this->employee->id,
            'expense_category_id' => $this->category->id,
            'file_path' => 'receipts/hold_block.png',
            'file_hash' => hash('sha256', 'hold-block-receipt'),
            'file_type' => 'png',
            'file_size_bytes' => 512,
            'vendor_name' => 'Hold Test Vendor',
            'transaction_date' => '2026-12-14',
            'total_amount' => 500.00,
            'converted_php_amount' => 500.00,
            'currency' => 'PHP',
            'status' => 'processed',
        ]);

        $this->withHeaders($this->authHeaders($this->employee))
            ->post('/api/reimbursements', [
                'description' => 'Blocked claim during hold',
                'expense_category_id' => $this->category->id,
                'event_type' => 'Client Meeting',
                'amount' => 500.00,
                'date' => '2026-12-14',
                'receipt_ids' => [$receipt->id],
                'report_file' => UploadedFile::fake()->create('report.pdf', 100, 'application/pdf'),
            ])
            ->assertStatus(403)
            ->assertJsonPath('code', 'PENALTY_HOLD_ACTIVE');

        $this->withHeaders($this->authHeaders($this->employee))
            ->post('/api/cash-advances', [
                'purpose' => 'Blocked cash advance during hold',
                'amount' => 1500.00,
                'expected_disbursement_date' => '2026-12-15',
                'expected_liquidation_date' => '2026-12-20',
                'documents' => [UploadedFile::fake()->create('ca.pdf', 100, 'application/pdf')],
            ])
            ->assertStatus(403)
            ->assertJsonPath('code', 'PENALTY_HOLD_ACTIVE');

        // Confirming the overdue payout clears the strike automatically
        $this->withHeaders($this->authHeaders($this->employee))
            ->postJson("/api/reimbursements/{$claim->id}/payout/confirm")
            ->assertOk()
            ->assertJsonPath('data.payout.status', Payout::STATUS_CONFIRMED);

        $this->assertDatabaseHas('penalty_strikes', [
            'user_id' => $this->employee->id,
            'source_module' => 'reimbursement',
            'source_id' => $claim->id,
            'status' => 'reset',
        ]);

        // New requests succeed again
        $this->withHeaders($this->authHeaders($this->employee))
            ->post('/api/reimbursements', [
                'description' => 'Allowed claim after confirm',
                'expense_category_id' => $this->category->id,
                'event_type' => 'Client Meeting',
                'amount' => 500.00,
                'date' => '2026-12-14',
                'receipt_ids' => [$receipt->id],
                'report_file' => UploadedFile::fake()->create('report_after.pdf', 100, 'application/pdf'),
            ])
            ->assertStatus(201);

        $this->withHeaders($this->authHeaders($this->employee))
            ->post('/api/cash-advances', [
                'purpose' => 'Allowed CA after confirm',
                'amount' => 1500.00,
                'expected_disbursement_date' => '2026-12-15',
                'expected_liquidation_date' => '2026-12-20',
                'documents' => [UploadedFile::fake()->create('ca_after.pdf', 100, 'application/pdf')],
            ])
            ->assertStatus(201);
    }

    public function test_disputed_pending_proof_verifying_and_confirmed_payouts_do_not_get_reminders_or_strikes(): void
    {
        $pastDisbursed = Carbon::parse('2026-12-01 10:00:00', 'Asia/Manila');
        $pastDue = Carbon::parse('2026-12-04 10:00:00', 'Asia/Manila');

        [, $disputedPayout] = $this->createClaimWithPayout([
            'status' => Payout::STATUS_DISPUTED,
            'disbursed_at' => $pastDisbursed,
            'response_due_at' => $pastDue,
            'timer_paused_at' => Carbon::parse('2026-12-03 10:00:00', 'Asia/Manila')->utc(),
            'remaining_business_seconds' => 86400,
        ], ['description' => 'Disputed Payout']);

        [, $pendingProofPayout] = $this->createClaimWithPayout([
            'status' => Payout::STATUS_PENDING_PROOF,
            'granted_at' => $pastDisbursed,
            'disbursed_at' => null,
            'response_due_at' => null,
        ], ['description' => 'Pending Proof Payout']);

        [, $verifyingPayout] = $this->createClaimWithPayout([
            'status' => Payout::STATUS_VERIFYING,
            'granted_at' => $pastDisbursed,
            'disbursed_at' => null,
            'response_due_at' => null,
        ], ['description' => 'Verifying Payout']);

        [$confirmedClaim, $confirmedPayout] = $this->createClaimWithPayout([
            'status' => Payout::STATUS_CONFIRMED,
            'disbursed_at' => $pastDisbursed,
            'response_due_at' => $pastDue,
            'confirmed_at' => Carbon::parse('2026-12-03 12:00:00', 'Asia/Manila')->utc(),
            'acknowledged_at' => null,
        ], ['description' => 'Confirmed Payout']);

        // Pre-existing active strike on a payout now marked status='confirmed' (even if acknowledged_at is null)
        $staleStrike = PenaltyStrike::create([
            'user_id' => $this->employee->id,
            'cycle_number' => 1,
            'source_module' => 'reimbursement',
            'source_id' => $confirmedClaim->id,
            'source_reference' => $confirmedClaim->reference_no,
            'trigger_type' => 'rmb_unsigned_overdue',
            'reason' => 'Old strike before confirmation.',
            'status' => 'active',
            'issued_by_name' => 'System',
        ]);

        Carbon::setTestNow(Carbon::parse('2026-12-14 08:00:00', 'Asia/Manila'));
        $this->artisan('payouts:process-reminders')->assertSuccessful();

        $this->assertSame(Payout::STATUS_DISPUTED, $disputedPayout->fresh()->status);
        $this->assertSame(Payout::STATUS_PENDING_PROOF, $pendingProofPayout->fresh()->status);
        $this->assertSame(Payout::STATUS_VERIFYING, $verifyingPayout->fresh()->status);
        $this->assertSame(Payout::STATUS_CONFIRMED, $confirmedPayout->fresh()->status);

        $this->assertSame(0, Notification::whereIn('type', [
            NotificationService::PAYOUT_CONFIRM_REMINDER_DAY1,
            NotificationService::PAYOUT_CONFIRM_REMINDER_DAY3,
        ])->count());

        $syncResult = app(PenaltyStrikeService::class)->syncUserStrikes($this->employee->id, Carbon::now('Asia/Manila'));
        $this->assertSame(0, $syncResult['created']);
        $this->assertSame(1, $syncResult['cleared']);
        $this->assertSame('reset', $staleStrike->fresh()->status);
        $this->assertSame(0, PenaltyStrike::where('user_id', $this->employee->id)->where('status', 'active')->count());
    }

    public function test_sync_user_strikes_respects_business_day_response_due_at_and_preserves_overdue_disputed_hold(): void
    {
        // Disbursed Fri Dec 4 10:00 PHT -> Dec 5/6 weekend, Dec 8 holiday -> response_due_at = Thu Dec 10 10:00 PHT
        // On Tue Dec 8 (4 calendar days later!), response_due_at is NOT yet reached -> NO strike!
        [$businessDayClaim, $businessDayPayout] = $this->createClaimWithPayout([
            'disbursed_at' => Carbon::parse('2026-12-04 10:00:00', 'Asia/Manila'),
            'response_due_at' => app(BusinessDayCalculator::class)->addBusinessDays(
                Carbon::parse('2026-12-04 10:00:00', 'Asia/Manila'),
                3
            ),
        ], ['description' => 'Weekend + Holiday Business Day Claim']);

        Carbon::setTestNow(Carbon::parse('2026-12-08 12:00:00', 'Asia/Manila'));
        $beforeDue = app(PenaltyStrikeService::class)->syncUserStrikes($this->employee->id, Carbon::now('Asia/Manila'));
        $this->assertSame(0, $beforeDue['created']);
        $this->assertSame(0, PenaltyStrike::where('source_id', $businessDayClaim->id)->count());

        // Past response_due_at (Thu Dec 10 11:00 PHT) -> strike IS issued
        Carbon::setTestNow(Carbon::parse('2026-12-10 11:00:00', 'Asia/Manila'));
        $afterDue = app(PenaltyStrikeService::class)->syncUserStrikes($this->employee->id, Carbon::now('Asia/Manila'));
        $this->assertSame(1, $afterDue['created']);

        // Anti-bypass: transitioning overdue payout to 'disputed' MUST preserve existing active strike
        $businessDayPayout->update([
            'status' => Payout::STATUS_DISPUTED,
            'timer_paused_at' => Carbon::now('UTC'),
            'remaining_business_seconds' => 0,
        ]);

        $whileDisputed = app(PenaltyStrikeService::class)->syncUserStrikes($this->employee->id, Carbon::now('Asia/Manila'));
        $this->assertSame(0, $whileDisputed['cleared']);
        $this->assertDatabaseHas('penalty_strikes', [
            'user_id' => $this->employee->id,
            'source_module' => 'reimbursement',
            'source_id' => $businessDayClaim->id,
            'status' => 'active',
        ]);
    }

    public function test_payout_dispute_notification_templates_format_php_and_log_emails(): void
    {
        $disputeResult = NotificationService::notifyPayoutDisputed(
            employeeId: $this->employee->id,
            reimbursementId: 501,
            referenceNo: 'RMB-2026-00501',
            employeeName: $this->employee->name,
            amount: 1250.00,
            reason: 'Funds did not reflect in BPI account.',
            payoutId: 77,
            disputeId: 12
        );

        $this->assertStringContainsString('PHP 1,250.00', $disputeResult['employee']->message);
        $this->assertSame(NotificationService::PAYOUT_DISPUTED, $disputeResult['employee']->type);
        $this->assertCount(1, $disputeResult['admins']);
        $this->assertSame(NotificationService::ADMIN_PAYOUT_DISPUTED, $disputeResult['admins']->first()->type);

        $awaitingPdf = NotificationService::notifyPayoutDisputeAwaitingPdf(
            userId: $this->employee->id,
            reimbursementId: 501,
            referenceNo: 'RMB-2026-00501',
            amount: 1250.00,
            payoutId: 77,
            disputeId: 12,
            note: 'Please upload official bank statement PDF.'
        );
        $this->assertSame(NotificationService::PAYOUT_DISPUTE_AWAITING_PDF, $awaitingPdf->type);
        $this->assertSame('Awaiting Official PDF', $awaitingPdf->metadata['status'] ?? null);

        $resolved = NotificationService::notifyPayoutDisputeResolved(
            userId: $this->employee->id,
            reimbursementId: 501,
            referenceNo: 'RMB-2026-00501',
            outcome: 'resolved_redisbursed',
            resolutionNotes: 'Re-disbursed remaining balance after bank return.',
            amount: 1250.00,
            payoutId: 77,
            disputeId: 12,
            differenceAmount: 500.00
        );
        $this->assertSame(NotificationService::PAYOUT_DISPUTE_RESOLVED, $resolved->type);
        $this->assertStringContainsString('PHP 1,250.00', $resolved->message);
        $this->assertStringContainsString('PHP 500.00', $resolved->message);

        $this->assertDatabaseHas('email_logs', [
            'user_id' => $this->employee->id,
            'type' => NotificationService::PAYOUT_DISPUTE_RESOLVED,
            'status' => 'sent',
        ]);
        $this->assertDatabaseHas('email_logs', [
            'user_id' => $this->finance->id,
            'type' => NotificationService::ADMIN_PAYOUT_DISPUTED,
            'status' => 'sent',
        ]);
    }

    public function test_extended_response_due_at_does_not_trigger_day3_reminder_on_elapsed_day3(): void
    {
        // Disbursed Mon Dec 7 10:00 PHT, Day 1 already sent, but deadline extended to Tue Dec 15 10:00 PHT (e.g., resumed dispute)
        [, $payout] = $this->createClaimWithPayout([
            'disbursed_at' => Carbon::parse('2026-12-07 10:00:00', 'Asia/Manila'),
            'response_due_at' => Carbon::parse('2026-12-15 10:00:00', 'Asia/Manila'),
            'day1_reminder_sent_at' => Carbon::parse('2026-12-09 08:00:00', 'Asia/Manila')->utc(),
        ]);

        // Fri Dec 11 08:00 PHT is 3 elapsed business days from Dec 7, but NOT the due date (Dec 15)
        Carbon::setTestNow(Carbon::parse('2026-12-11 08:00:00', 'Asia/Manila'));
        $this->artisan('payouts:process-reminders')->assertSuccessful();

        $this->assertNull($payout->fresh()->day3_reminder_sent_at);
        $this->assertSame(0, Notification::where('type', NotificationService::PAYOUT_CONFIRM_REMINDER_DAY3)->count());

        // On actual due date (Tue Dec 15 08:00 PHT), Day 3 fires once
        Carbon::setTestNow(Carbon::parse('2026-12-15 08:00:00', 'Asia/Manila'));
        $this->artisan('payouts:process-reminders')->assertSuccessful();

        $this->assertNotNull($payout->fresh()->day3_reminder_sent_at);
        $this->assertSame(1, Notification::where('type', NotificationService::PAYOUT_CONFIRM_REMINDER_DAY3)->count());
    }

    public function test_sync_user_strikes_normalizes_timezone_day_boundaries_without_skew(): void
    {
        // Legacy payout (response_due_at null) granted at 2026-12-06 18:00:00 UTC (= Dec 7 02:00 PHT)
        $grantedUtc = Carbon::parse('2026-12-06 18:00:00', 'UTC');
        [$claim] = $this->createClaimWithPayout([
            'granted_at' => $grantedUtc,
            'disbursed_at' => null,
            'response_due_at' => null,
        ], ['description' => 'Timezone Boundary Legacy Claim']);

        // Passing Asia/Manila time 2026-12-10 01:00:00 (= 2026-12-09 17:00:00 UTC)
        // Elapsed UTC calendar days: Dec 6 -> Dec 9 = exactly 3 days (NOT strictly > 3 days)
        $manilaNow = Carbon::parse('2026-12-10 01:00:00', 'Asia/Manila');
        $earlyResult = app(PenaltyStrikeService::class)->syncUserStrikes($this->employee->id, $manilaNow);
        $this->assertSame(0, $earlyResult['created']);
        $this->assertSame(0, PenaltyStrike::where('source_id', $claim->id)->count());

        // Next UTC day (2026-12-10 08:00 UTC = Dec 10 16:00 PHT): Dec 6 < Dec 7 -> strike issued
        $afterGraceResult = app(PenaltyStrikeService::class)->syncUserStrikes(
            $this->employee->id,
            Carbon::parse('2026-12-10 16:00:00', 'Asia/Manila')
        );
        $this->assertSame(1, $afterGraceResult['created']);
    }

    public function test_record_automatic_strike_is_atomically_deduplicated_inside_transaction(): void
    {
        [$claim] = $this->createClaimWithPayout();

        $service = app(PenaltyStrikeService::class);
        $method = new ReflectionMethod(PenaltyStrikeService::class, 'recordAutomaticStrike');
        $method->setAccessible(true);

        $first = $method->invoke(
            $service,
            $this->employee->id,
            1,
            'reimbursement',
            $claim->id,
            $claim->reference_no,
            'rmb_unsigned_overdue',
            'First concurrent call'
        );
        $second = $method->invoke(
            $service,
            $this->employee->id,
            1,
            'reimbursement',
            $claim->id,
            $claim->reference_no,
            'rmb_unsigned_overdue',
            'Concurrent duplicate call'
        );

        $this->assertInstanceOf(PenaltyStrike::class, $first);
        $this->assertNull($second);
        $this->assertSame(1, PenaltyStrike::where('user_id', $this->employee->id)->where('source_id', $claim->id)->count());
        $this->assertSame(1, AuditLog::where('action_type', 'PENALTY_STRIKE_ISSUED')->count());
    }

    public function test_payout_reminders_command_is_scheduled_weekdays_at_0800_manila(): void
    {
        $events = collect(app(Schedule::class)->events());
        $event = $events->first(fn ($item) => str_contains((string) $item->command, 'payouts:process-reminders'));

        $this->assertNotNull($event);
        $this->assertSame('0 8 * * 1-5', $event->expression);
        $this->assertSame('Asia/Manila', $event->timezone);
    }
}
