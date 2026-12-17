<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('ecg_recordings', 'uploaded_by')) {
            Schema::table('ecg_recordings', function (Blueprint $table): void {
                $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::table('ecg_recordings', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('uploaded_by');
        });
    }
};
