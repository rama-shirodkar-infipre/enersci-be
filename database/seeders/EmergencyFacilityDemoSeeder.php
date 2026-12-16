<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class EmergencyFacilityDemoSeeder extends Seeder
{
    /** Add sample lookup values without changing any user accounts. */
    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new \RuntimeException('Demo values can only be seeded locally or in testing.');
        }

        $now = now();
        $catalogues = [
            'emergency_trigger_types' => [
                ['code' => 'patient_help_request', 'name' => 'Patient requested urgent help'],
                ['code' => 'ecg_device_alert', 'name' => 'ECG device alert'],
                ['code' => 'clinician_escalation', 'name' => 'Clinician escalation'],
            ],
            'facility_types' => [
                ['code' => 'hospital', 'name' => 'Hospital'],
                ['code' => 'medical_centre', 'name' => 'Medical Centre'],
                ['code' => 'dispensary', 'name' => 'Dispensary'],
            ],
            'facility_capabilities' => [
                ['code' => 'ecg', 'name' => 'ECG'],
                ['code' => 'emergency_care', 'name' => 'Emergency Care'],
                ['code' => 'cardiology', 'name' => 'Cardiology'],
                ['code' => 'inpatient_care', 'name' => 'Inpatient Care'],
            ],
            'referral_service_types' => [
                ['code' => 'emergency_care', 'name' => 'Emergency Care'],
                ['code' => 'cardiology', 'name' => 'Cardiology'],
                ['code' => 'general_medicine', 'name' => 'General Medicine'],
            ],
            'share_data_categories' => [
                ['code' => 'ecg_waveform', 'name' => 'ECG waveform'],
            ],
        ];

        foreach ($catalogues as $table => $items) {
            foreach ($items as $item) {
                DB::table($table)->updateOrInsert(
                    ['code' => $item['code']],
                    [
                        'name' => $item['name'],
                        'is_active' => true,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ],
                );
            }
        }

        DB::table('emergency_trigger_types')->where('code', 'konkani')->delete();

        foreach ([
            ['code' => 'low', 'name' => 'Low', 'sort_order' => 1],
            ['code' => 'medium', 'name' => 'Medium', 'sort_order' => 2],
            ['code' => 'high', 'name' => 'High', 'sort_order' => 3],
            ['code' => 'critical', 'name' => 'Critical', 'sort_order' => 4],
        ] as $urgency) {
            DB::table('emergency_urgency_levels')->updateOrInsert(
                ['code' => $urgency['code']],
                [
                    'name' => $urgency['name'],
                    'sort_order' => $urgency['sort_order'],
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            );
        }

        foreach ([
            ['code' => 'monitor', 'name' => 'Monitor and follow up', 'requires_referral' => false],
            ['code' => 'refer_to_facility', 'name' => 'Refer to a facility', 'requires_referral' => true],
            ['code' => 'resolved', 'name' => 'Resolved after clinical review', 'requires_referral' => false],
        ] as $disposition) {
            DB::table('clinical_dispositions')->updateOrInsert(
                ['code' => $disposition['code']],
                [
                    'name' => $disposition['name'],
                    'requires_referral' => $disposition['requires_referral'],
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            );
        }

        $region = DB::table('regions')->where('is_active', true)->orderBy('id')->first();
        $hospitalTypeId = DB::table('facility_types')->where('code', 'hospital')->value('id');
        if ($region && $hospitalTypeId) {
            $demoFacility = DB::table('facilities')
                ->where('name', 'Demo Facility for Postman Testing')
                ->where('region_id', $region->id)
                ->first();
            $facilityValues = [
                'type_id' => $hospitalTypeId,
                'district_id' => null,
                'address' => 'Local test data only',
                'timezone' => 'Asia/Kolkata',
                'verified_at' => $now,
                'accepting_patients' => true,
                'is_active' => true,
                'updated_at' => $now,
            ];

            if ($demoFacility) {
                DB::table('facilities')->where('id', $demoFacility->id)->update($facilityValues);
                $facilityId = (int) $demoFacility->id;
            } else {
                $facilityId = DB::table('facilities')->insertGetId(array_merge($facilityValues, [
                    'name' => 'Demo Facility for Postman Testing',
                    'region_id' => $region->id,
                    'created_at' => $now,
                ]));
            }

            foreach (['emergency_care', 'cardiology', 'ecg'] as $capabilityCode) {
                $capabilityId = DB::table('facility_capabilities')->where('code', $capabilityCode)->value('id');
                if ($capabilityId) {
                    DB::table('facility_capability_assignments')->updateOrInsert(
                        ['facility_id' => $facilityId, 'capability_id' => $capabilityId],
                        ['is_available' => true, 'verified_at' => $now],
                    );
                }
            }
        }

        $this->command?->info('Sample emergency and facility lookup values are ready. User accounts were not changed.');
        if (isset($facilityId)) {
            $this->command?->info('Demo facility ID: '.$facilityId.' (local test data only).');
        } else {
            $this->command?->warn('No active region was found, so no demo facility was created.');
        }
    }
}
