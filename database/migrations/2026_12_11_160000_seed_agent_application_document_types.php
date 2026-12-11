<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        foreach ([
            ['national_id', 'National ID'],
            ['profile_photo', 'Profile photograph'],
            ['address_proof', 'Address proof'],
            ['business_appointment_letter', 'Business / appointment letter'],
            ['tax_payment_details', 'Tax / payment details'],
        ] as [$code, $name]) {
            DB::table('field_document_types')->insertOrIgnore([
                'application_type' => 'agent',
                'code' => $code,
                'name' => $name,
                'required' => true,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('field_document_types')->where('application_type', 'agent')
            ->whereIn('code', ['national_id', 'profile_photo', 'address_proof', 'business_appointment_letter', 'tax_payment_details'])
            ->delete();
    }
};
