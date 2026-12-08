<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('service_tiers', function (Blueprint $table): void {
            $table->unsignedSmallInteger('consultation_duration_minutes')->nullable();
        });

        Schema::table('slot_holds', function (Blueprint $table): void {
            $table->foreignId('consultation_id')->nullable()->unique()->constrained('consultations')->nullOnDelete();
            $table->string('timezone', 80)->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('slot_holds', function (Blueprint $table): void {
            $table->dropForeign(['consultation_id']);
            $table->dropUnique(['consultation_id']);
            $table->dropColumn(['consultation_id', 'timezone']);
        });

        Schema::table('service_tiers', function (Blueprint $table): void {
            $table->dropColumn('consultation_duration_minutes');
        });
    }
};
