<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('slot_holds') && ! Schema::hasColumn('slot_holds', 'booking_type')) {
            Schema::table('slot_holds', function (Blueprint $table): void {
                $table->string('booking_type', 20)->default('scheduled')->after('service_tier_id');
            });
        }

        if (Schema::hasTable('consultations') && ! Schema::hasColumn('consultations', 'booking_type')) {
            Schema::table('consultations', function (Blueprint $table): void {
                $table->string('booking_type', 20)->default('scheduled')->after('service_mode_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('consultations') && Schema::hasColumn('consultations', 'booking_type')) {
            Schema::table('consultations', function (Blueprint $table): void {
                $table->dropColumn('booking_type');
            });
        }
        if (Schema::hasTable('slot_holds') && Schema::hasColumn('slot_holds', 'booking_type')) {
            Schema::table('slot_holds', function (Blueprint $table): void {
                $table->dropColumn('booking_type');
            });
        }
    }
};
