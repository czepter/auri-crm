<?php

namespace App\Settings\Http\Controllers;

use App\Automation\Enums\WorkflowMode;
use App\Automation\Models\WorkflowDefinition;
use App\Catalog\Models\Package;
use App\Concerns\AuthorizesStaffSettings;
use App\Crm\Models\FormTemplate;
use App\Crm\Models\ProjectType;
use App\Crm\Models\Stage;
use App\Crm\Models\TaskTemplate;
use App\Documents\Enums\DocumentTemplateType;
use App\Documents\Models\DocumentTemplate;
use App\Enums\StaffRole;
use App\Gallery\Models\GalleryPreset;
use App\Http\Controllers\Controller;
use App\Integration\Enums\IntegrationKind;
use App\Integration\Models\StudioIntegration;
use App\Models\StaffInvitation;
use App\Models\StudioSettings;
use App\Models\User;
use App\Notifications\Support\TelegramClient;
use App\Numbering\Actions\AllocateDocumentNumber;
use App\Numbering\Enums\DocumentType;
use App\Numbering\Models\NumberRange;
use App\Portal\Support\LegalTexts;
use App\Privacy\Models\StudioExport;
use App\Settings\Support\StudioReadiness;
use App\Support\LiveUpdate;
use App\Tax\Data\TaxContext;
use App\Tax\Enums\TaxCategory;
use Inertia\Inertia;
use Inertia\Response;

class SettingsOverviewController extends Controller
{
    use AuthorizesStaffSettings;

    public const INVITATION_EXPIRING_HOURS = 48;

    public function __invoke(
        StudioReadiness $readiness,
        AllocateDocumentNumber $allocator,
        TelegramClient $telegram,
    ): Response {
        $this->authorizeSettings();

        $settings = StudioSettings::current();
        $viewer = auth('staff')->user();
        $isOwner = $viewer?->role === StaffRole::Admin;

        $missingForQuote = $readiness->missingForQuote();
        $missingForInvoice = $readiness->missingForInvoice();

        $ranges = NumberRange::query()->get()->keyBy(fn (NumberRange $range) => $range->document_type->value);
        $nextNumber = fn (DocumentType $type): ?string => $ranges->has($type->value)
            ? $allocator->preview($ranges->get($type->value))
            : null;

        $pendingInvitations = StaffInvitation::query()->pending()->get(['expires_at']);
        $expiringCutoff = now()->addHours(self::INVITATION_EXPIRING_HOURS);

        $aiIntegration = StudioIntegration::query()
            ->where('kind', IntegrationKind::Ai)
            ->first();

        $latestExport = StudioExport::query()->orderByDesc('id')->first(['status']);

        return Inertia::render('Settings/Overview', [
            'missing' => LiveUpdate::live(self::groupMissing($missingForQuote, $missingForInvoice)),
            'missingForQuote' => LiveUpdate::live($missingForQuote),
            'missingForInvoice' => LiveUpdate::live($missingForInvoice),
            'areas' => LiveUpdate::live([
                'general' => [
                    'href' => '/einstellungen/allgemein',
                    'displayName' => $settings->display_name,
                    'city' => $settings->city,
                    'vatMode' => $settings->vat_mode,
                    'vatRate' => TaxContext::for($attributes['issued_at'] ?? now())->rate(TaxCategory::Standard),
                ],
                'email' => [
                    'href' => '/einstellungen/email',
                    'fromAddress' => $settings->mailFromAddress(),
                    'replyMissing' => $settings->replyAddress() === null,
                    'clientsEnabled' => (bool) $settings->mail_clients_enabled,
                ],
                'payment' => [
                    'href' => '/einstellungen/zahlung',
                    'paymentTermDays' => (int) $settings->payment_term_days,
                    'ibanPresent' => filled($settings->bank_iban),
                    'stripeEnabled' => (bool) $settings->payments_stripe_enabled,
                    'stripeMode' => $settings->payments_stripe_mode,
                ],
                'layout' => [
                    'href' => '/einstellungen/layout',
                    'documentLayout' => $settings->document_layout,
                ],
                'numbering' => [
                    'href' => '/einstellungen/nummernkreise',
                    'nextInvoiceNumber' => $nextNumber(DocumentType::Invoice),
                    'nextQuoteNumber' => $nextNumber(DocumentType::Quote),
                    'nextCreditNoteNumber' => $nextNumber(DocumentType::CreditNote),
                ],
                'portal' => [
                    'href' => '/einstellungen/portal',
                    'open' => ! (bool) $settings->portal_maintenance_enabled,
                    'acceptQuotesEnabled' => (bool) $settings->portal_accept_quotes_enabled,
                    'paymentStatusEnabled' => (bool) $settings->portal_payment_status_enabled,
                    'messagingMode' => (string) $settings->portal_messaging_mode,
                ],
                'portalContact' => [
                    'href' => '/einstellungen/portal/kontakt',
                    'configured' => filled($settings->portal_contact_name)
                        || filled($settings->portal_contact_email)
                        || filled($settings->portal_contact_phone),
                    'name' => $settings->portal_contact_name,
                ],
                'imprintTerms' => [
                    'href' => '/einstellungen/impressum-agb',
                    'impressum' => LegalTexts::url('impressum') !== null,
                    'datenschutz' => LegalTexts::url('datenschutz') !== null,
                    'agb' => LegalTexts::url('agb') !== null,
                    'widerruf' => LegalTexts::url('widerruf') !== null,
                ],
                'stages' => [
                    'href' => '/auftraege/einstellungen/stufen',
                    'activeStageCount' => Stage::query()->active()->count(),
                    'projectTypeCount' => ProjectType::query()->active()->count(),
                ],
                'contracts' => [
                    'href' => '/einstellungen/vertraege',
                    'mode' => $settings->contractMode()->value,
                    'templateCount' => DocumentTemplate::query()
                        ->current()
                        ->ofType(DocumentTemplateType::Contract)
                        ->count(),
                ],
                'packages' => [
                    'href' => '/pakete',
                    'activeCount' => Package::query()->active()->count(),
                ],
                'templates' => [
                    'href' => '/vorlagen',
                    'documentCount' => DocumentTemplate::query()->current()->count(),
                    'formCount' => FormTemplate::query()->where('is_active', true)->count(),
                    'taskCount' => TaskTemplate::query()->active()->count(),
                    'galleryPresetCount' => GalleryPreset::query()->count(),
                ],
                'workflows' => [
                    'href' => '/workflows',
                    'activeCount' => WorkflowDefinition::query()
                        ->where('mode', '!=', WorkflowMode::Off->value)
                        ->count(),
                    'totalCount' => WorkflowDefinition::query()->count(),
                    'paused' => (bool) $settings->workflows_paused,
                ],
                'retention' => [
                    'href' => '/einstellungen/aufbewahrung',
                    'months' => $settings->retention_months,
                ],
                'telegram' => [
                    'href' => '/einstellungen/telegram',
                    'enabled' => $telegram->enabled(),
                    'connectedCount' => User::query()->whereNotNull('telegram_chat_id')->count(),
                ],
                'export' => [
                    'href' => '/einstellungen/export',
                    'latestStatus' => $latestExport?->status?->value,
                ],
                'ai' => [
                    'href' => '/einstellungen/ki',
                    'enabled' => (bool) ($aiIntegration?->enabled ?? false),
                ],
                'audit' => [
                    'href' => '/einstellungen/protokoll',
                    'available' => $isOwner,
                ],
                'deletion' => [
                    'href' => '/einstellungen/studio-loeschen',
                    'available' => $isOwner,
                    'scheduledAt' => $settings->deletion_requested_at?->toIso8601String(),
                    'deletionDate' => $settings->deletionDate()?->toDateString(),
                ],
            ]),
            'team' => LiveUpdate::live([
                'href' => '/team',
                'memberCount' => User::query()->count(),
                'pendingInvitationCount' => $pendingInvitations->count(),
                'expiringInvitationCount' => $pendingInvitations
                    ->filter(fn (StaffInvitation $invitation) => $invitation->expires_at->lte($expiringCutoff))
                    ->count(),
            ]),
        ]);
    }

    /**
     * @param  list<string>  $missingForQuote
     * @param  list<string>  $missingForInvoice
     * @return list<array{key: string, href: string, fields: list<string>, blocks: string}>
     */
    private static function groupMissing(array $missingForQuote, array $missingForInvoice): array
    {
        $groups = [
            [
                'key' => 'bank',
                'href' => '/einstellungen/zahlung',
                'fields' => ['bank_account_holder', 'bank_iban'],
                'blocks' => 'invoice',
            ],
            [
                'key' => 'widerruf',
                'href' => '/einstellungen/impressum-agb',
                'fields' => ['widerruf'],
                'blocks' => 'quote',
            ],
            [
                'key' => 'legal_entity',
                'href' => '/einstellungen/allgemein',
                'fields' => ['legal_name', 'legal_form', 'representative', 'street', 'postcode', 'city'],
                'blocks' => 'quote',
            ],
            [
                'key' => 'tax',
                'href' => '/einstellungen/allgemein',
                'fields' => ['tax_number'],
                'blocks' => 'invoice',
            ],
            [
                'key' => 'register',
                'href' => '/einstellungen/allgemein',
                'fields' => ['register_number', 'register_court'],
                'blocks' => 'invoice',
            ],
        ];

        $all = array_values(array_unique([...$missingForQuote, ...$missingForInvoice]));
        $items = [];

        foreach ($groups as $group) {
            $present = array_values(array_intersect($group['fields'], $all));

            if ($present === []) {
                continue;
            }

            $items[] = [
                'key' => $group['key'],
                'href' => $group['href'],
                'fields' => $present,
                'blocks' => $group['blocks'],
            ];
        }

        return $items;
    }
}
