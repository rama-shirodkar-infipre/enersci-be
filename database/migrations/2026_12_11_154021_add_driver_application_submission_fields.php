<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('field_applications', function (Blueprint $table): void {
            $table->foreignId('region_id')->nullable()->after('sponsor_agent_id')->constrained('regions');
            $table->string('operating_area', 180)->nullable()->after('region_id');
            $table->text('address')->nullable()->after('operating_area');
            $table->timestamp('declaration_accepted_at')->nullable()->after('submitted_at');
        });

        if (! DB::table('roles')->where('code', 'driver')->exists()) {
            DB::table('roles')->insert([
                'id' => ((int) DB::table('roles')->max('id')) + 1,
                'code' => 'driver',
                'name' => 'Driver',
                'description' => 'Approved patient-transport driver',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $documents = [
            ['national_id', 'National ID'],
            ['driving_licence', 'Driving licence'],
            ['profile_photo', 'Profile photograph'],
            ['address_proof', 'Address proof'],
            ['vehicle_association', 'Vehicle / association letter'],
            ['police_clearance', 'Police clearance'],
        ];
        foreach ($documents as [$code, $name]) {
            DB::table('field_document_types')->insertOrIgnore([
                'application_type' => 'driver',
                'code' => $code,
                'name' => $name,
                'required' => true,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('field_applications', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('region_id');
            $table->dropColumn(['operating_area', 'address', 'declaration_accepted_at']);
        });
    }
};
