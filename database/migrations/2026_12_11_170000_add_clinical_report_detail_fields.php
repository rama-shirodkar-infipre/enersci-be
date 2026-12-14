<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('clinical_report_versions', 'content_sha256')) {
            Schema::table('clinical_report_versions', function (Blueprint $table): void {
                $table->char('content_sha256', 64)->nullable()->after('content');
            });
        }

        foreach (['clinical_finding', 'interpretation', 'recommendation', 'follow_up'] as $column) {
            if (! Schema::hasColumn('clinical_report_versions', $column)) {
                Schema::table('clinical_report_versions', function (Blueprint $table) use ($column): void {
                    $table->longText($column)->nullable()->after('content_sha256');
                });
            }
        }

        if (! Schema::hasColumn('ecg_recordings', 'speed_mm_s')) {
            Schema::table('ecg_recordings', function (Blueprint $table): void {
                $table->unsignedSmallInteger('speed_mm_s')->nullable()->after('sampling_rate');
            });
        }

        DB::table('clinical_report_versions')->whereNull('content_sha256')->orderBy('id')->chunkById(500, function ($versions): void {
            foreach ($versions as $version) {
                DB::table('clinical_report_versions')->where('id', $version->id)->update([
                    'content_sha256' => hash('sha256', json_encode([
                        'content' => (string) $version->content,
                        'clinical_finding' => $version->clinical_finding,
                        'interpretation' => $version->interpretation,
                        'recommendation' => $version->recommendation,
                        'follow_up' => $version->follow_up,
                    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)),
                ]);
            }
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('clinical_report_versions', 'content_sha256')) {
            Schema::table('clinical_report_versions', function (Blueprint $table): void {
                $table->dropColumn(['content_sha256', 'clinical_finding', 'interpretation', 'recommendation', 'follow_up']);
            });
        }

        if (Schema::hasColumn('ecg_recordings', 'speed_mm_s')) {
            Schema::table('ecg_recordings', function (Blueprint $table): void {
                $table->dropColumn('speed_mm_s');
            });
        }
    }
};
