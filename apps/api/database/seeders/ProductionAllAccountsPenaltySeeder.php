<?php

namespace Database\Seeders;

use App\Modules\Penalties\Database\Seeders\ProductionAllAccountsPenaltySeeder as ModuleProductionAllAccountsPenaltySeeder;
use Illuminate\Database\Seeder;

class ProductionAllAccountsPenaltySeeder extends Seeder
{
    public function run(): void
    {
        $this->call(ModuleProductionAllAccountsPenaltySeeder::class);
    }
}
