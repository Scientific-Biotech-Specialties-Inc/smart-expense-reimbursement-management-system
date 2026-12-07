<?php

namespace Tests\Feature;

use App\Modules\Penalties\Database\Seeders\PenaltyManagementSeeder;
use App\Modules\Penalties\Models\PenaltyAppeal;
use App\Modules\Penalties\Models\PenaltyStrike;
use App\Modules\Penalties\Services\PenaltyStrikeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PenaltyManagementSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeder_populates_all_penalty_management_states_and_is_idempotent(): void
    {
        Storage::fake('supabase');

        $this->seed(PenaltyManagementSeeder::class);

        $firstStrikeCount = PenaltyStrike::count();
        $firstAppealCount = PenaltyAppeal::count();

        $this->assertSame(12, $firstStrikeCount);
        $this->assertSame(2, $firstAppealCount);

        $overview = app(PenaltyStrikeService::class)->getAdminOverview();
        $this->assertSame(2, $overview['kpis']['penalized_count']);
        $this->assertSame(1, $overview['kpis']['pending_appeals_count']);
        $this->assertSame(1, $overview['kpis']['warning_count']);
        $this->assertSame(1, $overview['kpis']['resolved_cycles_count']);

        // Running again must not duplicate rows or throw on unique constraint
        $this->seed(PenaltyManagementSeeder::class);
        $this->assertSame($firstStrikeCount, PenaltyStrike::count());
        $this->assertSame($firstAppealCount, PenaltyAppeal::count());
    }
}
