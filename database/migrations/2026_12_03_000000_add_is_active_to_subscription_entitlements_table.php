<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscription_entitlements', function (Blueprint $table): void {
            $table->boolean('is_active')->default(true)->after('value');
            $table->index(['plan_id', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::table('subscription_entitlements', function (Blueprint $table): void {
            $table->dropIndex(['plan_id', 'is_active']);
            $table->dropColumn('is_active');
        });
    }
};
