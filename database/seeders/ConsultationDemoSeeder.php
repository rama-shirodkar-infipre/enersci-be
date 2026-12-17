<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ConsultationDemoSeeder extends Seeder
{
    /** Add local accounts and master records for trying the consultation API. */
    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new \RuntimeException('Consultation demo data can only be seeded locally or in testing.');
        }

        $now = now();
        $password = 'DemoPassword123!';

        $admin = User::updateOrCreate(
            ['email' => 'demo.admin@example.test'],
            [
                'name' => 'Demo Admin',
                'phone' => null,
                'password' => 'Admin@123',
                'status' => 'active',
            ],
        );

        $patient = User::updateOrCreate(
            ['email' => 'demo.patient@example.test'],
            [
                'name' => 'Demo Patient',
                'phone' => null,
                'password' => $password,
                'status' => 'active',
            ],
        );

        $clinician = User::updateOrCreate(
            ['email' => 'demo.cardiologist@example.test'],
            [
                'name' => 'Demo Cardiologist',
                'phone' => null,
                'password' => $password,
                'status' => 'active',
            ],
        );

        $this->assignRole((int) $admin->id, (int) DB::table('roles')->where('code', 'admin')->value('id'), $now);
        $this->assignRole((int) $patient->id, (int) DB::table('roles')->where('code', 'patient')->value('id'), $now);
        $this->assignRole((int) $clinician->id, (int) DB::table('roles')->where('code', 'cardiologist')->value('id'), $now);

        DB::table('patient_profiles')->updateOrInsert(
            ['user_id' => $patient->id],
            [
                'identity_status' => 'unverified',
                'profile_version' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        );

        DB::table('clinician_profiles')->updateOrInsert(
            ['user_id' => $clinician->id],
            [
                'verification_status' => 'verified',
                'public_name' => 'Demo Cardiologist',
                'created_at' => $now,
                'updated_at' => $now,
            ],
        );

        $serviceModeIds = [];
        foreach ([
            'chat' => 'Chat Consultation',
            'phone' => 'Phone Consultation',
            'video' => 'Video Consultation',
            'in_person' => 'In-person Consultation',
            'other' => 'Other Consultation',
        ] as $code => $name) {
            DB::table('service_modes')->updateOrInsert(
                ['code' => $code],
                [
                    'name' => $name,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            );
            $serviceModeIds[$code] = (int) DB::table('service_modes')->where('code', $code)->value('id');
        }
        $serviceModeId = $serviceModeIds['video'];

        DB::table('service_tiers')->updateOrInsert(
            ['code' => 'demo-cardiology'],
            [
                'name' => 'Demo Cardiology Consultation',
                'summary' => 'Local-only sample tier for trying the consultation API.',
                'sla_minutes' => 60,
                'consultation_duration_minutes' => 30,
                'is_enabled' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        );
        $serviceTierId = (int) DB::table('service_tiers')->where('code', 'demo-cardiology')->value('id');

        DB::table('specialties')->updateOrInsert(
            ['code' => 'cardiology'],
            ['name' => 'Cardiology', 'is_active' => true, 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now],
        );
        $specialtyId = (int) DB::table('specialties')->where('code', 'cardiology')->value('id');
        DB::table('service_tier_specialties')->updateOrInsert([
            'service_tier_id' => $serviceTierId,
            'specialty_id' => $specialtyId,
        ]);
        DB::table('clinician_specialties')->updateOrInsert([
            'clinician_id' => $clinician->id,
            'specialty_id' => $specialtyId,
        ]);

        for ($dayOfWeek = 0; $dayOfWeek <= 6; $dayOfWeek++) {
            DB::table('availability_windows')->updateOrInsert(
                [
                    'clinician_id' => $clinician->id,
                    'day_of_week' => $dayOfWeek,
                    'starts_at' => '09:00:00',
                ],
                [
                    'ends_at' => '17:00:00',
                    'timezone' => 'Asia/Kolkata',
                    'accepts_immediate' => false,
                    'max_concurrent_bookings' => 1,
                    'effective_from' => $now->toDateString(),
                    'effective_to' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            );
        }

        DB::table('currencies')->updateOrInsert(
            ['code' => 'TST'],
            [
                'name' => 'Demo Test Currency',
                'minor_unit' => 2,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        );
        $currencyId = (int) DB::table('currencies')->where('code', 'TST')->value('id');

        DB::table('payment_providers')->updateOrInsert(
            ['code' => 'simulated'],
            [
                'name' => 'Local Simulated Payment Provider',
                'environment' => 'sandbox',
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        );

        $rateStart = '2020-01-01 00:00:00';
        foreach ($serviceModeIds as $modeId) {
            DB::table('service_tier_rates')->updateOrInsert(
                [
                    'service_tier_id' => $serviceTierId,
                    'service_mode_id' => $modeId,
                    'region_id' => null,
                    'currency_id' => $currencyId,
                    'effective_from' => $rateStart,
                ],
                [
                    'amount_minor' => 2500,
                    'effective_to' => null,
                    'created_by' => $admin->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            );
        }

        DB::table('clinician_service_tiers')->updateOrInsert(
            [
                'clinician_id' => $clinician->id,
                'service_tier_id' => $serviceTierId,
            ],
            [
                'eligible_from' => $now->toDateString(),
                'eligible_to' => null,
                'is_active' => true,
            ],
        );

        $this->command?->table(
            ['Role', 'Email', 'Password', 'User ID'],
            [
                ['Admin', $admin->email, $password, $admin->id],
                ['Patient', $patient->email, $password, $patient->id],
                ['Cardiologist', $clinician->email, $password, $clinician->id],
            ],
        );

        $this->command?->info('Demo service tier ID: '.$serviceTierId);
        $this->command?->info('Demo service mode ID: '.$serviceModeId);
        $this->command?->info('Demo currency ID: '.$currencyId.' (TST 25.00 sample price)');
        $this->command?->info('Demo cardiologist ID: '.$clinician->id);
    }

    private function assignRole(int $userId, int $roleId, Carbon $now): void
    {
        DB::table('role_assignments')->updateOrInsert(
            [
                'user_id' => $userId,
                'role_id' => $roleId,
            ],
            [
                'scope_type' => null,
                'scope_id' => null,
                'assigned_by' => null,
                'starts_at' => null,
                'ends_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        );
    }
}
