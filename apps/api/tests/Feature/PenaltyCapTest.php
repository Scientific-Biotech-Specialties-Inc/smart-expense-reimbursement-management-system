<?php

namespace Tests\Feature;

use App\Modules\CashAdvances\Models\CashAdvance;
use App\Modules\Liquidations\Models\PenaltyRecord;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Shared\Services\PenaltySyncService;
use App\Modules\Users\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PenaltyCapTest extends TestCase
{
    use RefreshDatabase;

    public function test_penalty_sync_caps_overdue_monetary_penalty_at_500_php_or_10_days(): void
    {
        $employee = User::create([
            'email' => 'awol-emp@serms.com',
            'name' => 'AWOL Employee',
            'role' => 'employee',
            'department' => 'Operations',
        ]);

        $today = Carbon::parse('2026-12-08');
        // 32 days past due -> 25 days past 7-day grace period
        $dueDate = $today->copy()->subDays(32)->toDateString();

        $advance = CashAdvance::create([
            'user_id' => $employee->id,
            'purpose' => 'Long overdue travel advance',
            'amount' => 5000.00,
            'outstanding_balance' => 5000.00,
            'expected_disbursement_date' => $today->copy()->subDays(40)->toDateString(),
            'expected_liquidation_date' => $dueDate,
            'status' => 'signed',
            'acknowledged_at' => $today->copy()->subDays(39),
        ]);

        $service = app(PenaltySyncService::class);
        $result = $service->syncAdvance($advance, true, $today);

        $advance->refresh();
        $records = PenaltyRecord::where('cash_advance_id', $advance->id)->orderBy('days_overdue')->get();

        $this->assertSame(10, $result['applied']);
        $this->assertCount(10, $records);
        $this->assertSame(range(1, 10), $records->pluck('days_overdue')->all());
        $this->assertEquals(500.00, (float) $records->sum('penalty_amount'));
        $this->assertEquals(5500.00, (float) $advance->outstanding_balance);
        $this->assertSame('overdue', $advance->status);

        // Subsequent sync 20 days later must not accrue any additional penalty
        $laterResult = $service->syncAdvance($advance, true, $today->copy()->addDays(20));
        $advance->refresh();

        $this->assertSame(0, $laterResult['applied']);
        $this->assertSame(10, PenaltyRecord::where('cash_advance_id', $advance->id)->count());
        $this->assertEquals(5500.00, (float) $advance->outstanding_balance);
    }

    public function test_preexisting_penalties_above_cap_remain_immutable_and_stop_accruing(): void
    {
        $employee = User::create([
            'email' => 'legacy-overdue@serms.com',
            'name' => 'Legacy Overdue Employee',
            'role' => 'employee',
            'department' => 'Operations',
        ]);

        $today = Carbon::parse('2026-12-08');
        // 30 days past due -> 23 days past 7-day grace period
        $dueDate = $today->copy()->subDays(30)->toDateString();

        $advance = CashAdvance::create([
            'user_id' => $employee->id,
            'purpose' => 'Legacy overdue advance',
            'amount' => 3000.00,
            'outstanding_balance' => 3600.00,
            'expected_disbursement_date' => $today->copy()->subDays(35)->toDateString(),
            'expected_liquidation_date' => $dueDate,
            'status' => 'overdue',
            'acknowledged_at' => $today->copy()->subDays(34),
        ]);

        for ($day = 1; $day <= 12; $day++) {
            PenaltyRecord::create([
                'cash_advance_id' => $advance->id,
                'days_overdue' => $day,
                'penalty_amount' => 50.00,
            ]);
        }

        $service = app(PenaltySyncService::class);
        $result = $service->syncAdvance($advance, true, $today);

        $advance->refresh();
        $this->assertSame(0, $result['applied']);
        $this->assertSame(0, $result['reverted']);
        $this->assertSame(12, PenaltyRecord::where('cash_advance_id', $advance->id)->count());
        $this->assertEquals(3600.00, (float) $advance->outstanding_balance);
    }

    public function test_compute_capped_penalty_helper_and_deadline_notification_cap_at_500_php(): void
    {
        $this->assertSame(10, PenaltySyncService::MAX_PENALTY_DAYS);
        $this->assertSame(500.00, PenaltySyncService::MAX_PENALTY_PHP);
        $this->assertSame(0.0, PenaltySyncService::computeCappedPenalty(0));
        $this->assertSame(250.0, PenaltySyncService::computeCappedPenalty(5));
        $this->assertSame(500.0, PenaltySyncService::computeCappedPenalty(10));
        $this->assertSame(500.0, PenaltySyncService::computeCappedPenalty(40));

        $employee = User::create([
            'email' => 'notif-cap@serms.com',
            'name' => 'Notif Cap Employee',
            'role' => 'employee',
            'department' => 'Operations',
        ]);

        $dueDate = Carbon::now()->startOfDay()->subDays(30)->toDateString();

        CashAdvance::create([
            'user_id' => $employee->id,
            'purpose' => 'Unliquidated AWOL advance',
            'amount' => 4000.00,
            'outstanding_balance' => 4000.00,
            'expected_disbursement_date' => Carbon::now()->startOfDay()->subDays(35)->toDateString(),
            'expected_liquidation_date' => $dueDate,
            'status' => 'signed',
            'acknowledged_at' => Carbon::now()->subDays(34),
        ]);

        $this->artisan('notifications:check-liquidation-deadlines')->assertSuccessful();

        $notif = Notification::where('user_id', $employee->id)
            ->where('type', 'liquidation_overdue')
            ->first();

        $this->assertNotNull($notif);
        $this->assertEquals(500.00, (float) ($notif->metadata['penalty_amount'] ?? 0));
    }
}
