<?php

namespace Database\Seeders;

use App\Modules\Penalties\Database\Seeders\PenaltyManagementSeeder as ModulePenaltyManagementSeeder;
use Illuminate\Database\Seeder;

class PenaltyManagementSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(ModulePenaltyManagementSeeder::class);
    }
}
