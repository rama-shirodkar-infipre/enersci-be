<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $hasEmergencyColumn = Schema::hasColumn('share_grants', 'emergency_case_id');
        $hasPurposeColumn = Schema::hasColumn('share_grants', 'purpose');
        $hasEmergencyForeignKey = collect(Schema::getForeignKeys('share_grants'))
            ->contains(fn (array $foreignKey): bool => in_array('emergency_case_id', $foreignKey['columns'], true));
        $hasEmergencyIndex = collect(Schema::getIndexes('share_grants'))
            ->contains(fn (array $index): bool => $index['name'] === 'share_grants_emergency_created_idx');

        Schema::table('share_grants', function (Blueprint $table): void {
            if (! Schema::hasColumn('share_grants', 'emergency_case_id')) {
                $table->foreignId('emergency_case_id')->nullable()->after('resource_id');
            }
            if (! Schema::hasColumn('share_grants', 'purpose')) {
                $table->string('purpose', 255)->nullable()->after('emergency_case_id');
            }
        });

        if (! $hasEmergencyForeignKey) {
            Schema::table('share_grants', function (Blueprint $table): void {
                $table->foreign('emergency_case_id')->references('id')->on('emergency_cases')->nullOnDelete();
            });
        }
        if (! $hasEmergencyIndex) {
            Schema::table('share_grants', function (Blueprint $table): void {
                $table->index(['emergency_case_id', 'created_at'], 'share_grants_emergency_created_idx');
            });
        }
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
