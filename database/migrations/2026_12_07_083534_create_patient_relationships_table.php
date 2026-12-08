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
        Schema::create('relationship_types', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name', 100);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        $now = now();
        DB::table('relationship_types')->insert(collect([
            ['father', 'Father'], ['mother', 'Mother'], ['son', 'Son'], ['daughter', 'Daughter'],
            ['spouse', 'Spouse'], ['brother', 'Brother'], ['sister', 'Sister'], ['other', 'Other'],
        ])->values()->map(fn (array $relation, int $index): array => [
            'code' => $relation[0],
            'name' => $relation[1],
            'sort_order' => $index + 1,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ])->all());

        Schema::create('patient_relationships', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('patient_id')->constrained('patient_profiles', 'user_id')->cascadeOnDelete();
            $table->foreignId('related_patient_id')->constrained('patient_profiles', 'user_id')->cascadeOnDelete();
            $table->foreignId('relationship_type_id')->constrained('relationship_types');
            $table->foreignId('created_by')->constrained('users');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['patient_id', 'related_patient_id']);
            $table->index(['related_patient_id', 'is_active']);
        });

        Schema::table('consultations', function (Blueprint $table): void {
            $table->foreignId('created_by')->nullable()->after('patient_id')->constrained('users');
            $table->index(['created_by', 'state']);
        });

        Schema::table('slot_holds', function (Blueprint $table): void {
            $table->foreignId('created_by')->nullable()->after('patient_id')->constrained('users');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('slot_holds', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('created_by');
        });
        Schema::table('consultations', function (Blueprint $table): void {
            $table->dropIndex(['created_by', 'state']);
            $table->dropConstrainedForeignId('created_by');
        });
        Schema::dropIfExists('patient_relationships');
        Schema::dropIfExists('relationship_types');
    }
};
