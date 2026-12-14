<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_priorities', function (Blueprint $table): void {
            $table->unsignedInteger('sla_minutes')->nullable()->after('sort_order');
        });
    }

    public function down(): void
    {
        Schema::table('support_priorities', function (Blueprint $table): void {
            $table->dropColumn('sla_minutes');
        });
    }
};
