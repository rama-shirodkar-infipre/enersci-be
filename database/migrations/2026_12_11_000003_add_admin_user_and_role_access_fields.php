<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('mfa_required')->default(false)->after('status');
        });

        Schema::table('roles', function (Blueprint $table): void {
            $table->string('scope', 40)->nullable()->after('description');
        });
    }

    public function down(): void
    {
        Schema::table('roles', function (Blueprint $table): void {
            $table->dropColumn('scope');
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('mfa_required');
        });
    }
};
