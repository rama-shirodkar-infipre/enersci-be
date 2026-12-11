<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('translation_entries')) {
            Schema::create('translation_entries', function (Blueprint $table): void {
                $table->id();
                $table->string('namespace', 80);
                $table->string('translation_key', 160);
                $table->foreignId('locale_id')->constrained('locales');
                $table->text('source_value');
                $table->text('value');
                $table->unsignedInteger('version')->default(1);
                $table->string('state', 20)->default('draft');
                $table->text('translator_note')->nullable();
                $table->foreignId('updated_by')->nullable()->constrained('users');
                $table->timestamps();
                $table->unique(['namespace', 'translation_key', 'locale_id', 'version'], 'translation_entries_version_unique');
                $table->index(['locale_id', 'state', 'namespace'], 'translation_entries_locale_state_index');
            });

            return;
        }

        if (! Schema::hasColumn('translation_entries', 'source_value') || ! Schema::hasColumn('translation_entries', 'translator_note')) {
            Schema::table('translation_entries', function (Blueprint $table): void {
                if (! Schema::hasColumn('translation_entries', 'source_value')) {
                    $table->text('source_value')->nullable()->after('translation_key');
                }
                if (! Schema::hasColumn('translation_entries', 'translator_note')) {
                    $table->text('translator_note')->nullable()->after('value');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('translation_entries') && (Schema::hasColumn('translation_entries', 'translator_note') || Schema::hasColumn('translation_entries', 'source_value'))) {
            Schema::table('translation_entries', function (Blueprint $table): void {
                $columns = [];
                if (Schema::hasColumn('translation_entries', 'translator_note')) $columns[] = 'translator_note';
                if (Schema::hasColumn('translation_entries', 'source_value')) $columns[] = 'source_value';
                $table->dropColumn($columns);
            });
        }
    }
};
