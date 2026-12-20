<?php

namespace Tests\Feature;

use App\Modules\CashAdvances\Models\CashAdvance;
use App\Modules\Liquidations\Models\PenaltyRecord;
use App\Modules\Penalties\Models\PenaltyStrike;
use App\Modules\Reimbursements\Models\Reimbursement;
use App\Modules\Reimbursements\Services\PrsReimbursementImportService;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ExternalSystemPenaltyHoldTest extends TestCase
{
    use RefreshDatabase;

    private string $internalSecret = 'external-hold-test-secret';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.cms.internal_secret' => $this->internalSecret,
            'services.prs.internal_secret' => $this->internalSecret,
            'services.ts.internal_secret'  => $this->internalSecret,
            'services.prs.webhook_secret'  => 'prs-webhook-secret-test',
        ]);

        Storage::fake('supabase');
        Queue::fake();
    }

    private function internalHeaders(): array
    {
        return [
            'Accept'            => 'application/json',
            'X-Internal-Secret' => $this->internalSecret,
        ];
    }

    private function createUser(string $email): User
    {
        return User::create([
            'name'       => 'External User',
            'email'      => $email,
            'password'   => bcrypt('password'),
            'role'       => 'employee',
            'department' => 'Sales & Marketing',
            'grade'      => 'L2',
        ]);
    }

    private function createActiveStrike(User $user): PenaltyStrike
    {
        return PenaltyStrike::create([
            'user_id'          => $user->id,
            'cycle_number'     => 1,
            'source_module'    => 'payout',
            'source_id'        => 1001,
            'source_reference' => 'PO-1001',
            'trigger_type'     => 'ca_unsigned_overdue',
            'reason'           => 'Unsigned overdue payout',
            'status'           => 'active',
            'issued_by_name'   => 'System',
        ]);
    }

    private function createUnpaidOverduePenalty(User $user, int $daysPastGrace = 3): CashAdvance
    {
        $penaltyAmount = $daysPastGrace * 50.00;
        $advance = CashAdvance::create([
            'user_id'                    => $user->id,
            'purpose'                    => 'Overdue field advance',
            'amount'                     => 1000.00,
            'outstanding_balance'        => 1000.00 + $penaltyAmount,
            'expected_disbursement_date' => now()->subDays(30)->toDateString(),
            'expected_liquidation_date'  => now()->subDays(7 + $daysPastGrace)->toDateString(),
            'status'                     => 'overdue',
        ]);

        for ($day = 1; $day <= $daysPastGrace; $day++) {
            PenaltyRecord::create([
                'cash_advance_id' => $advance->id,
                'days_overdue'    => $day,
                'penalty_amount'  => 50.00,
            ]);
        }

        return $advance;
    }

    private function prsReimbursementPayload(int $activityId, ?string $email, int $imageSize = 100): array
    {
        $payload = [
            'activity_id'   => $activityId,
            'employee_name' => 'Field Rep',
            'institution'   => 'Test Clinic',
            'activity_type' => 'Client Visit',
            'description'   => 'Meals and parking',
            'receipts'      => [UploadedFile::fake()->image("receipt-{$activityId}.jpg", $imageSize, $imageSize)],
        ];

        if ($email !== null) {
            $payload['employee_email'] = $email;
        }

        return $payload;
    }

    private function tsReimbursementPayload(int $ticketId, ?string $email): array
    {
        $payload = [
            'ticket_id'     => $ticketId,
            'ticket_number' => "TS-{$ticketId}",
            'employee_name' => 'Field Tech',
            'amount'        => 250.00,
            'description'   => 'On-site support',
            'expense_date'  => now()->toDateString(),
            'receipts'      => [UploadedFile::fake()->image("ts-receipt-{$ticketId}.jpg", 100, 100)],
        ];

        if ($email !== null) {
            $payload['employee_email'] = $email;
        }

        return $payload;
    }

    private function prsCashAdvancePayload(int $itineraryId, ?string $email): array
    {
        $payload = [
            'itinerary_id'               => $itineraryId,
            'employee_name'              => 'Field Rep',
            'client_name'                => 'Acme Hospital',
            'purpose'                    => 'Client visit travel',
            'amount'                     => 1500.00,
            'expected_disbursement_date' => now()->addDays(1)->toDateString(),
            'expected_liquidation_date'  => now()->addDays(7)->toDateString(),
        ];

        if ($email !== null) {
            $payload['employee_email'] = $email;
        }

        return $payload;
    }

    public function test_missing_email_is_rejected_with_403_on_external_import_services(): void
    {
        $this->expectException(\App\Modules\Penalties\Exceptions\PenaltyHoldException::class);
        $this->expectExceptionCode(403);

        try {
            app(PrsReimbursementImportService::class)->import([
                'source_system'        => 'prs',
                'source_submission_id' => 'sub-missing-email',
                'source_user'          => ['name' => 'No Email User'],
                'receipt'              => [
                    'invoice_number'     => 'INV-100',
                    'transaction_date'   => now()->toDateString(),
                    'tin'                => '123-456-789-000',
                    'vendor_name'        => 'Vendor A',
                    'vat_classification' => 'non-vat',
                    'total_amount'       => 250.00,
                ],
                'reimbursement'        => [
                    'description' => 'Missing email test',
                    'amount'      => 250.00,
                    'date'        => now()->toDateString(),
                ],
            ]);
        } catch (\App\Modules\Penalties\Exceptions\PenaltyHoldException $e) {
            $this->assertSame('MISSING_ACCOUNT_EMAIL', $e->errorCode);
            throw $e;
        }
    }

    public function test_unpaid_overdue_penalty_blocks_prs_and_ts_reimbursements_and_prs_cash_advance(): void
    {
        $user = $this->createUser('overdue.ext@sbsi.com');
        $this->createUnpaidOverduePenalty($user, 3);

        $this->post('/api/internal/prs/reimbursements', $this->prsReimbursementPayload(9101, $user->email), $this->internalHeaders())
            ->assertStatus(403)
            ->assertJsonPath('code', 'MONETARY_PENALTY_HOLD_ACTIVE')
            ->assertJsonPath('unpaid_penalty_total', 150);

        $this->post('/api/internal/ts/reimbursements', $this->tsReimbursementPayload(9201, $user->email), $this->internalHeaders())
            ->assertStatus(403)
            ->assertJsonPath('code', 'MONETARY_PENALTY_HOLD_ACTIVE')
            ->assertJsonPath('unpaid_penalty_total', 150);

        $this->postJson('/api/internal/prs/cash-advances', $this->prsCashAdvancePayload(9301, $user->email), $this->internalHeaders())
            ->assertStatus(403)
            ->assertJsonPath('code', 'MONETARY_PENALTY_HOLD_ACTIVE')
            ->assertJsonPath('unpaid_penalty_total', 150);
    }

    public function test_active_strike_blocks_prs_and_ts_reimbursements_and_prs_cash_advance(): void
    {
        $user = $this->createUser('striked.ext@sbsi.com');
        $this->createActiveStrike($user);

        $this->post('/api/internal/prs/reimbursements', $this->prsReimbursementPayload(9102, $user->email), $this->internalHeaders())
            ->assertStatus(403)
            ->assertJsonPath('code', 'PENALTY_HOLD_ACTIVE');

        $this->post('/api/internal/ts/reimbursements', $this->tsReimbursementPayload(9202, $user->email), $this->internalHeaders())
            ->assertStatus(403)
            ->assertJsonPath('code', 'PENALTY_HOLD_ACTIVE');

        $this->postJson('/api/internal/prs/cash-advances', $this->prsCashAdvancePayload(9302, $user->email), $this->internalHeaders())
            ->assertStatus(403)
            ->assertJsonPath('code', 'PENALTY_HOLD_ACTIVE');
    }

    public function test_prs_webhook_returns_403_for_unpaid_overdue_penalty(): void
    {
        $user = $this->createUser('webhook.overdue@sbsi.com');
        $this->createUnpaidOverduePenalty($user, 4);

        $payload = json_encode([
            'event'                => 'prs.reimbursement.requested',
            'source_system'        => 'prs',
            'source_submission_id' => 'wh-overdue-1',
            'source_user'          => [
                'name'  => 'Webhook User',
                'email' => $user->email,
            ],
            'receipt'              => [
                'invoice_number'     => 'INV-WH-1',
                'transaction_date'   => now()->toDateString(),
                'tin'                => '123-456-789-000',
                'vendor_name'        => 'Vendor B',
                'vat_classification' => 'non-vat',
                'total_amount'       => 300.00,
            ],
            'reimbursement'        => [
                'description' => 'Webhook claim',
                'amount'      => 300.00,
                'date'        => now()->toDateString(),
            ],
        ]);

        $timestamp = (string) time();
        $signature = 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $payload, 'prs-webhook-secret-test');

        $this->call(
            'POST',
            '/api/reimbursements/webhooks/prs',
            [],
            [],
            [],
            [
                'CONTENT_TYPE'          => 'application/json',
                'HTTP_ACCEPT'           => 'application/json',
                'HTTP_X_PRS_EVENT'      => 'prs.reimbursement.requested',
                'HTTP_X_PRS_TIMESTAMP'  => $timestamp,
                'HTTP_X_PRS_SIGNATURE'  => $signature,
                'HTTP_X_PRS_DELIVERY_ID'=> 'dlv-overdue-1',
            ],
            $payload
        )
            ->assertStatus(403)
            ->assertJsonPath('code', 'MONETARY_PENALTY_HOLD_ACTIVE');
    }

    public function test_unknown_email_is_allowed_and_idempotent_retry_still_succeeds_after_penalty(): void
    {
        $unknownEmail = 'brandnew.ext@sbsi.com';

        $createRes = $this->post('/api/internal/prs/reimbursements', $this->prsReimbursementPayload(9105, $unknownEmail), $this->internalHeaders());
        $createRes->assertStatus(201);

        $user = User::where('email', $unknownEmail)->firstOrFail();
        $this->createUnpaidOverduePenalty($user, 2);

        // Existing active request retry still returns 200 (idempotent).
        $this->post('/api/internal/prs/reimbursements', $this->prsReimbursementPayload(9105, $unknownEmail), $this->internalHeaders())
            ->assertStatus(200);

        // New request from the now-penalized account is blocked with 403.
        $this->post('/api/internal/prs/reimbursements', $this->prsReimbursementPayload(9106, $unknownEmail, 120), $this->internalHeaders())
            ->assertStatus(403)
            ->assertJsonPath('code', 'MONETARY_PENALTY_HOLD_ACTIVE');

        $this->assertSame(1, Reimbursement::where('prs_activity_id', 9105)->count());
        $this->assertSame(0, Reimbursement::where('prs_activity_id', 9106)->count());
    }
}
