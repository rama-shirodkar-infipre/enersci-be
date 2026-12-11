<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('share_grants', function (Blueprint $table): void {
            $table->foreignId('emergency_case_id')->nullable()->after('resource_id')
                ->constrained('emergency_cases')->nullOnDelete();
            $table->string('purpose', 255)->nullable()->after('emergency_case_id');
            $table->index(['emergency_case_id', 'created_at'], 'share_grants_emergency_created_idx');
        });
    }

    public function down(): void
    {
        Schema::table('share_grants', function (Blueprint $table): void {
            $table->dropForeign(['emergency_case_id']);
            $table->dropIndex('share_grants_emergency_created_idx');
            $table->dropColumn(['emergency_case_id', 'purpose']);
        });
    }
};
