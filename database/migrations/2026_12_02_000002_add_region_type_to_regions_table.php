<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('regions', function (Blueprint $table): void {
            $table->string('region_type', 30)->default('region')->after('name');
            $table->index(['country_id', 'region_type', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::table('regions', function (Blueprint $table): void {
            $table->dropIndex(['country_id', 'region_type', 'is_active']);
            $table->dropColumn('region_type');
        });
    }
};
