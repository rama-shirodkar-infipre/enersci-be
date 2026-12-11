<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ecg_recordings', function (Blueprint $table): void {
            if (! Schema::hasColumn('ecg_recordings', 'heart_rate_bpm')) {
                $table->unsignedSmallInteger('heart_rate_bpm')->nullable();
            }
            if (! Schema::hasColumn('ecg_recordings', 'battery_percent')) {
                $table->unsignedTinyInteger('battery_percent')->nullable();
            }
            if (! Schema::hasColumn('ecg_recordings', 'quality_percent')) {
                $table->decimal('quality_percent', 5, 2)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('ecg_recordings', function (Blueprint $table): void {
            $table->dropColumn(['heart_rate_bpm', 'battery_percent', 'quality_percent']);
        });
    }
};
