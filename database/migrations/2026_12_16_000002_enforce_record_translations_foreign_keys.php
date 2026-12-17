<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('record_translations')) {
            return;
        }

        $engine = DB::table('information_schema.tables')
            ->where('table_schema', DB::getDatabaseName())->where('table_name', 'record_translations')->value('engine');
        if (strtolower((string) $engine) !== 'innodb') {
            DB::statement('ALTER TABLE `record_translations` ENGINE=InnoDB');
        }

        foreach ([
            'record_translations_locale_id_foreign' => ['locale_id', 'locales'],
            'record_translations_updated_by_foreign' => ['updated_by', 'users'],
        ] as $constraint => [$column, $target]) {
            $exists = DB::table('information_schema.referential_constraints')
                ->where('constraint_schema', DB::getDatabaseName())->where('constraint_name', $constraint)->exists();
            if (! $exists) {
                $indexExists = DB::table('information_schema.statistics')
                    ->where('table_schema', DB::getDatabaseName())->where('table_name', 'record_translations')
                    ->where('index_name', $constraint)->exists();
                if ($indexExists) {
                    DB::statement('ALTER TABLE `record_translations` DROP INDEX `'.$constraint.'`');
                }
                $deleteRule = $column === 'updated_by' ? 'SET NULL' : 'CASCADE';
                DB::statement('ALTER TABLE `record_translations` ADD CONSTRAINT `'.$constraint.'` FOREIGN KEY (`'.$column.'`) REFERENCES `'.$target.'` (`id`) ON DELETE '.$deleteRule);
            }
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('record_translations')) {
            return;
        }
        foreach (['record_translations_locale_id_foreign', 'record_translations_updated_by_foreign'] as $constraint) {
            $exists = DB::table('information_schema.referential_constraints')
                ->where('constraint_schema', DB::getDatabaseName())->where('constraint_name', $constraint)->exists();
            if ($exists) {
                DB::statement('ALTER TABLE `record_translations` DROP FOREIGN KEY `'.$constraint.'`');
            }
        }
    }
};
