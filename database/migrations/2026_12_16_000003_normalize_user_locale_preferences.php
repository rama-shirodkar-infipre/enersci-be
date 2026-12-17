<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'preferred_locale_id')) {
            return;
        }
        $englishId = DB::table('locales')->where('code', 'en')->where('is_active', true)->value('id');
        if ($englishId === null) {
            return;
        }

        DB::table('users')->whereNotNull('preferred_locale_id')
            ->whereNotIn('preferred_locale_id', DB::table('locales')->where('is_active', true)->select('id'))
            ->update(['preferred_locale_id' => $englishId, 'updated_at' => now()]);
    }

    public function down(): void
    {
        // A user's old locale preference cannot be restored safely after that locale is disabled.
    }
};
