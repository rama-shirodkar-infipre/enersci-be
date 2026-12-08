<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('medical_items', function (Blueprint $table): void {
            $table->timestamp('archived_at')->nullable();
            $table->foreignId('archived_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('archive_reason', 500)->nullable();
            $table->index(['patient_id', 'archived_at']);
        });
    }

    public function down(): void
    {
        Schema::table('medical_items', function (Blueprint $table): void {
            $table->dropForeign(['archived_by']);
            $table->dropIndex(['patient_id', 'archived_at']);
            $table->dropColumn(['archived_at', 'archived_by', 'archive_reason']);
        });
    }
};
