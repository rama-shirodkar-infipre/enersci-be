<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            $this->command?->warn('Demo data is disabled outside local and testing environments.');
            return;
        }

        $this->call([
            ConsultationDemoSeeder::class,
            EmergencyFacilityDemoSeeder::class,
            AdminApiDemoSeeder::class,
            FullWorkflowDemoSeeder::class,
        ]);
    }
}
