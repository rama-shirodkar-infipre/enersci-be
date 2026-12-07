<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('medical_item_revisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('medical_item_id')->constrained('medical_items')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->string('change_type', 20);
            $table->json('item_snapshot');
            $table->foreignId('changed_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['medical_item_id', 'version']);
            $table->index(['medical_item_id', 'created_at']);
        });

        // Seed the standard categories needed by the patient medical history API.
        $now = now();
        DB::table('medical_item_types')->insertOrIgnore([
            ['code' => 'condition', 'name' => 'Condition', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => 'allergy', 'name' => 'Allergy', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => 'medication', 'name' => 'Medication', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('medical_item_revisions');
    }
};
