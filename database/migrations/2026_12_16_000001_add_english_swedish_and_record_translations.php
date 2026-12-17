<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('record_translations', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->id();
            $table->string('translatable_type', 80);
            $table->unsignedBigInteger('translatable_id');
            $table->foreignId('locale_id')->constrained('locales')->cascadeOnDelete();
            $table->string('field_key', 80);
            $table->longText('field_value');
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['translatable_type', 'translatable_id', 'locale_id', 'field_key'], 'record_translations_entity_locale_field_unique');
            $table->index(['translatable_type', 'translatable_id'], 'record_translations_entity_index');
        });

        $now = now();
        DB::table('locales')->updateOrInsert(
            ['code' => 'en'],
            ['name' => 'English', 'fallback_code' => null, 'is_active' => true, 'updated_at' => $now, 'created_at' => $now],
        );
        DB::table('locales')->updateOrInsert(
            ['code' => 'sv'],
            ['name' => 'Swedish', 'fallback_code' => 'en', 'is_active' => true, 'updated_at' => $now, 'created_at' => $now],
        );
        DB::table('locales')->whereNotIn('code', ['en', 'sv'])->update(['is_active' => false, 'updated_at' => $now]);

        // Keep existing preference references intact while switching the active
        // platform language list to the two languages requested by the product.
        $configuration = DB::table('business_settings')
            ->where('scope_type', 'platform')->whereNull('scope_id')
            ->where('setting_key', 'platform_configuration')
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>', $now))
            ->orderByDesc('version')->first();
        if ($configuration) {
            $value = json_decode($configuration->setting_value, true);
            if (is_array($value)) {
                $value['default_locale_code'] = 'en';
                DB::table('business_settings')->where('id', $configuration->id)->update([
                    'setting_value' => json_encode($value, JSON_THROW_ON_ERROR),
                    'updated_at' => $now,
                ]);
            }
        }

        $swedish = [
            'Administration Portal' => 'Administrationsportal', 'Welcome back' => 'Välkommen tillbaka',
            'Email address' => 'E-postadress', 'Password' => 'Lösenord', 'Forgot password?' => 'Glömt lösenordet?',
            'Keep me signed in on this device' => 'Håll mig inloggad på den här enheten', 'Sign in' => 'Logga in',
            'Sign out' => 'Logga ut', 'Command centre' => 'Översikt', 'Dashboard' => 'Kontrollpanel',
            'Analytics' => 'Analys', 'Patients' => 'Patienter', 'Cardiologists' => 'Kardiologer',
            'ECG monitoring' => 'EKG-övervakning', 'ECG Monitoring' => 'EKG-övervakning',
            'Emergency' => 'Akutärenden', 'Emergency & triage' => 'Akutärenden och triage',
            'Consultations' => 'Konsultationer', 'Specialists' => 'Specialister',
            'Specialist network' => 'Specialistnätverk', 'Payments' => 'Betalningar',
            'Clinical reports' => 'Kliniska rapporter', 'Communications' => 'Kommunikation',
            'Notifications' => 'Aviseringar', 'Support' => 'Support', 'Support Tickets' => 'Supportärenden',
            'Facilities' => 'Vårdinrättningar', 'Devices' => 'Enheter', 'Devices & facilities' => 'Enheter och vårdinrättningar',
            'Agents & drivers' => 'Agenter och förare', 'Users & roles' => 'Användare och roller',
            'Users & Roles' => 'Användare och roller', 'Settings & audit' => 'Inställningar och granskning',
            'Settings & Masters' => 'Inställningar och grunddata', 'Audit Events' => 'Granskningshändelser',
            'Access Control' => 'Åtkomstkontroll', 'Module Master' => 'Modulhantering',
            'Configuration' => 'Konfiguration', 'Audit log' => 'Granskningslogg',
            'Consent & privacy' => 'Samtycke och integritet', 'Integrations' => 'Integrationer',
            'Languages' => 'Språk', 'Language management' => 'Språkinställningar',
            'Add language' => 'Lägg till språk', 'Enabled languages' => 'Aktiverade språk',
            'Primary language' => 'Standardspråk', 'Translation coverage' => 'Översättningstäckning',
            'Applications synchronised' => 'Synkroniserade appar', 'English' => 'Engelska', 'Swedish' => 'Svenska',
            'Save' => 'Spara', 'Save changes' => 'Spara ändringar', 'Cancel' => 'Avbryt', 'Close' => 'Stäng',
            'Edit' => 'Redigera', 'Delete' => 'Ta bort', 'Add' => 'Lägg till', 'View' => 'Visa',
            'Search' => 'Sök', 'Search patient, ECG or consultation...' => 'Sök patient, EKG eller konsultation...',
            'All' => 'Alla', 'Active' => 'Aktiv', 'Inactive' => 'Inaktiv', 'Status' => 'Status',
            'Name' => 'Namn', 'Email' => 'E-post', 'Phone' => 'Telefon', 'Region' => 'Region',
            'Actions' => 'Åtgärder', 'Details' => 'Uppgifter', 'History' => 'Historik',
            'Export report' => 'Exportera rapport', 'Add patient' => 'Lägg till patient',
            'Save configuration' => 'Spara konfiguration', 'Immediate consultation fee' => 'Avgift för omedelbar konsultation',
            'Scheduled consultation fee' => 'Avgift för bokad konsultation', 'Service availability' => 'Tillgänglighet',
            'Recent transactions' => 'Senaste transaktioner', 'Prepare settlement' => 'Förbered utbetalning',
            'Reconcile' => 'Stäm av', 'Open' => 'Öppna', 'Critical' => 'Kritisk', 'Finance' => 'Ekonomi',
            'Clinical' => 'Klinisk', 'Help centre' => 'Hjälpcenter', 'Active role' => 'Aktiv roll',
            'Role-based access active' => 'Rollbaserad åtkomst aktiv', 'Download report' => 'Ladda ner rapport',
            'Open secure session' => 'Öppna säker session', 'Clinical notes' => 'Kliniska anteckningar',
            'Patient history' => 'Patienthistorik', 'Live ECG' => 'Live-EKG', 'Complete' => 'Slutför',
            'Save clinical notes' => 'Spara kliniska anteckningar', 'Platform operational' => 'Plattformen är i drift',
            'Invite user' => 'Bjud in användare', 'Send invitation' => 'Skicka inbjudan', 'Roles' => 'Roller',
            'Scope type' => 'Omfattningstyp', 'Scope ID' => 'Omfattnings-ID', 'Require MFA' => 'Kräv MFA',
            'Select Role' => 'Välj roll', 'Module' => 'Modul', 'Delete' => 'Ta bort',
            'No results found' => 'Inga resultat hittades', 'Loading...' => 'Laddar...',
            'No records found' => 'Inga poster hittades', 'Previous' => 'Föregående', 'Next' => 'Nästa',
            'Submit' => 'Skicka', 'Required' => 'Obligatoriskt', 'Optional' => 'Valfritt',
            'Draft' => 'Utkast', 'Published' => 'Publicerad', 'Save draft translation' => 'Spara översättningsutkast',
            'Publish translation' => 'Publicera översättning', 'Translation required' => 'Översättning krävs',
            'The selected language catalogue could not be loaded.' => 'Det gick inte att läsa in språkets översättningar.',
        ];

        $englishLocaleId = (int) DB::table('locales')->where('code', 'en')->value('id');
        $swedishLocaleId = (int) DB::table('locales')->where('code', 'sv')->value('id');
        foreach ($swedish as $source => $value) {
            $key = strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', '_', $source) ?? '', '_'));
            foreach ([[$englishLocaleId, $source], [$swedishLocaleId, $value]] as [$localeId, $translatedValue]) {
                if (! $localeId) {
                    continue;
                }
                $exists = DB::table('translation_entries')->where('namespace', 'admin_web.common')
                    ->where('translation_key', $key)->where('locale_id', $localeId)->where('state', 'published')->exists();
                if ($exists) {
                    continue;
                }
                $version = ((int) DB::table('translation_entries')->where('namespace', 'admin_web.common')
                    ->where('translation_key', $key)->where('locale_id', $localeId)->max('version')) + 1;
                DB::table('translation_entries')->insert([
                    'namespace' => 'admin_web.common', 'translation_key' => $key, 'locale_id' => $localeId,
                    'source_value' => $source, 'value' => $translatedValue, 'version' => $version,
                    'state' => 'published', 'translator_note' => 'Initial English/Swedish platform catalogue.',
                    'updated_by' => null, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('record_translations');
    }
};
