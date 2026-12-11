<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ecg_recordings', function (Blueprint $table): void {
            $table->unsignedSmallInteger('heart_rate_bpm')->nullable();
            $table->unsignedTinyInteger('battery_percent')->nullable();
            $table->decimal('quality_percent', 5, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ecg_recordings', function (Blueprint $table): void {
            $table->dropColumn(['heart_rate_bpm', 'battery_percent', 'quality_percent']);
        });
    }
};
