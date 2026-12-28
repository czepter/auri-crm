<?php

namespace App\Portal\Http\Controllers;

use App\Documents\Enums\DocumentTemplateType;
use App\Documents\Models\DocumentTemplate;
use App\Documents\Support\DocumentMergeData;
use App\Documents\Support\InlineHtmlSanitizer;
use App\Documents\Support\MergeFieldResolver;
use App\Http\Controllers\Controller;
use App\Models\StudioSettings;
use App\Portal\Support\LegalTexts;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Ein Rechtstext, den das Studio selbst geschrieben hat: dieselbe Vorlage wie
 * Angebot und Rechnung, nur ohne Briefkopf und ohne PDF — ein Kunde liest AGB
 * und Widerrufsbelehrung im Browser, und beim Annehmen muss der Text neben dem
 * Häkchen erreichbar sein.
 *
 * Wie ImpressumController öffentlich und auch bei geschlossenem Portal
 * erreichbar: ein Vertragstext, der hinter einer Wartungsseite liegt, ist zum
 * Zeitpunkt des Vertragsschlusses nicht gestellt worden.
 */
class LegalTextController extends Controller
{
    public function __invoke(string $text, DocumentMergeData $merge): Response
    {
        abort_unless(in_array($text, LegalTexts::ALL, true), 404);

        $family = LegalTexts::family($text);

        abort_if($family === null, 404);

        $template = DocumentTemplate::query()
            ->current()
            ->ofType(DocumentTemplateType::Legal)
            ->where('family_id', $family)
            ->firstOrFail();

        return Inertia::render('Rechtstext', [
            'title' => $template->name,
            'body' => InlineHtmlSanitizer::document(MergeFieldResolver::resolve(InlineHtmlSanitizer::document($template->body, keepMergeHref: true) ?? '', $merge->forStudio(), escape: true)) ?? '',
            'addressee' => $text === 'widerruf' ? array_values(array_filter([
                StudioSettings::current()->postalLine(),
                StudioSettings::current()->portal_contact_email,
            ])) : [],
        ]);
    }
}
