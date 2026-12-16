<?php

namespace App\Console\Commands;

use Database\Seeders\DatabaseSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ResetLocalDemoData extends Command
{
    protected $signature = 'demo:reset-and-seed {--force : Confirm the destructive local demo-data reset}';
    protected $description = 'Reset local transactional data and seed connected ENERSCI demo workflows';

    /** Master/configuration data is retained so roles, navigation and admin setup remain intact. */
    private const PRESERVED_TABLES = [
        'migrations',
        'roles', 'permissions', 'role_permissions', 'modules', 'role_module_permissions',
        'countries', 'regions', 'districts', 'languages', 'locales',
        'specialties', 'service_tiers', 'service_tier_specialties', 'service_modes', 'currencies',
        'relationship_types', 'medical_item_types', 'measurement_units', 'data_rights_request_types',
        'emergency_trigger_types', 'emergency_urgency_levels', 'clinical_dispositions', 'facility_types', 'facility_capabilities',
        'referral_service_types', 'share_data_categories', 'support_categories', 'support_priorities',
        'cancellation_reason_codes', 'field_document_types', 'notification_templates',
        'device_vendors', 'device_models',
        'faq_translations', 'faqs', 'translation_entries',
    ];

    public function handle(): int
    {
        if (! app()->environment('local', 'testing') || config('database.connections.'.config('database.default').'.database') !== 'enersci_ecg') {
            $this->error('Refusing reset: this command only runs against the local enersci_ecg database.');
            return self::FAILURE;
        }

        if (! $this->option('force') && ! $this->confirm('Delete local transactional, user, session, token and audit data, then create demo records?')) {
            $this->info('No data was changed.');
            return self::SUCCESS;
        }

        $tables = collect(DB::select('SHOW TABLES'))->map(fn ($row) => array_values((array) $row)[0]);
        $preserved = array_flip(self::PRESERVED_TABLES);
        $deletedTables = $tables->reject(fn ($table) => isset($preserved[$table]))->values();

        try {
            DB::transaction(function () use ($deletedTables): void {
                DB::statement('SET FOREIGN_KEY_CHECKS=0');
                try {
                    foreach ($deletedTables as $table) {
                        DB::table($table)->delete();
                    }
                } finally {
                    DB::statement('SET FOREIGN_KEY_CHECKS=1');
                }

                $seeder = app(DatabaseSeeder::class);
                $seeder->setCommand($this);
                $seeder->run();
            });
        } catch (\Throwable $exception) {
            report($exception);
            $this->error('Reset and seeding failed; transactional deletes were rolled back. '.$exception->getMessage());
            return self::FAILURE;
        }

        $this->info('Local demo data reset and seeded successfully.');
        $this->line('Cleared '.$deletedTables->count().' transactional/system tables; preserved '.($tables->count() - $deletedTables->count()).' master/configuration tables.');
        return self::SUCCESS;
    }
}
