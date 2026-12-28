<?php

use App\Documents\Enums\DocumentTemplateType;
use App\Documents\Support\StarterBlockSerializer;
use App\Documents\Support\StarterTemplateCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Visus\Cuid2\Cuid2;

return new class extends Migration
{
    private const KEYS = [
        'mail-inquiry-available',
        'mail-inquiry-pricing',
        'mail-inquiry-booked',
    ];

    public function up(): void
    {
        $now = now();

        foreach (DB::table('studio_settings')->get(['tenant_id', 'client_register']) as $settings) {
            $register = $settings->client_register ?: 'formal';

            foreach (self::KEYS as $key) {
                $entry = StarterTemplateCatalog::find($key, $register);

                if ($entry === null) {
                    continue;
                }

                $exists = DB::table('document_templates')
                    ->where('tenant_id', $settings->tenant_id)
                    ->where('type', DocumentTemplateType::Mail->value)
                    ->where('name', $entry['name'])
                    ->where('is_current', true)
                    ->exists();

                if ($exists) {
                    continue;
                }

                DB::table('document_templates')->insert([
                    'tenant_id' => $settings->tenant_id,
                    'public_id' => (string) new Cuid2,
                    'family_id' => (string) new Cuid2,
                    'version' => 1,
                    'type' => $entry['type'],
                    'shoot_kind' => $entry['shootKind'],
                    'name' => $entry['name'],
                    'subject' => $entry['subject'] ?? null,
                    'body' => StarterBlockSerializer::toHtml($entry['blocks']),
                    'blocks' => json_encode($entry['blocks']),
                    'is_current' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void {}
};
