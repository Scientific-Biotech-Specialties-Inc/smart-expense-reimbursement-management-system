<?php

namespace Tests\Feature;

use App\Modules\Penalties\Database\Seeders\PenaltyManagementSeeder;
use App\Modules\Penalties\Models\PenaltyStrike;
use App\Modules\Penalties\Services\PenaltyStrikeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PenaltyManagementSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeder_populates_all_penalty_management_states_and_is_idempotent(): void
    {
        $this->seed(PenaltyManagementSeeder::class);

        $firstStrikeCount = PenaltyStrike::count();
        $this->assertSame(7, $firstStrikeCount);

        $overview = app(PenaltyStrikeService::class)->getAdminOverview();
        $this->assertSame(3, $overview['kpis']['penalized_count']);
        $this->assertSame(4, $overview['kpis']['active_strikes_total']);
        $this->assertSame(3, $overview['kpis']['auto_cleared_count']);

        // Running again must not duplicate rows or throw on unique constraint
        $this->seed(PenaltyManagementSeeder::class);
        $this->assertSame($firstStrikeCount, PenaltyStrike::count());
    }
}
