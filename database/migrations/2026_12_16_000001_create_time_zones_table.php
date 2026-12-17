<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('time_zones', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 80)->unique();
            $table->string('name', 120);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        $now = now();
        $zones = [
            'Africa/Dar_es_Salaam' => 'Dar es Salaam',
            'Africa/Nairobi' => 'Nairobi',
            'America/Los_Angeles' => 'Los Angeles',
            'America/New_York' => 'New York',
            'Asia/Dubai' => 'Dubai',
            'Asia/Kolkata' => 'Kolkata',
            'Europe/London' => 'London',
            'UTC' => 'UTC',
        ];

        DB::table('time_zones')->insert(array_map(
            static fn (string $code, string $name): array => [
                'code' => $code,
                'name' => $name,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            array_keys($zones),
            array_values($zones),
        ));
    }

    public function down(): void
    {
        Schema::dropIfExists('time_zones');
    }
};
