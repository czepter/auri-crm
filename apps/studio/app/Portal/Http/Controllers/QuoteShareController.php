<?php

namespace App\Portal\Http\Controllers;

use App\Documents\Actions\RecordDocumentView;
use App\Documents\Support\DocumentMergeData;
use App\Documents\Support\InlineHtmlSanitizer;
use App\Documents\Support\MergeFieldResolver;
use App\Http\Controllers\Controller;
use App\Portal\Screens\ReadQuoteAcceptance;
use App\Portal\Support\LegalTexts;
use App\Portal\Support\PortalSettings;
use App\Quotes\Actions\AcceptQuote;
use App\Quotes\Data\QuoteData;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Quotes\Support\QuoteFigures;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The "abgespecktes Portal" a quote's own share link opens: the same
 * Quotes/Show.vue a logged-in contact sees on QuoteController, but reached by
 * the quote's own share_token rather than a portal session — no contact, no
 * portal_visible, no login. share_token is the whole access rule, the same
 * way a GalleryDownloadLink token is its download screen's.
 */
class QuoteShareController extends Controller
{
    public function show(Quote $quote, PortalSettings $settings, ReadQuoteAcceptance $acceptance): Response
    {
        $quote->loadMissing(['items', 'predecessor', 'paymentStages', 'case', 'recipientContact']);

        return Inertia::render('Quotes/Show', [
            'contact' => ['name' => ''],
            'showSwitcher' => false,
            'project' => ['id' => $quote->case->public_id, 'name' => $quote->case->name],
            'canAccept' => $this->acceptable($quote, $settings),
            'viewUrl' => "/angebot/{$quote->share_token}/teilen/gesehen",
            'acceptUrl' => "/angebot/{$quote->share_token}/teilen/annehmen",
            'imageUrlBase' => "/angebot/{$quote->share_token}/teilen",
            'quote' => [
                ...QuoteData::forPortal($quote)->toArray(),
                // #480: the letter as the client reads it — fields filled, escaped.
                ...collect(['intro' => $quote->intro, 'outro' => $quote->outro])->map(fn (?string $html) => MergeFieldResolver::resolve(
                    InlineHtmlSanitizer::letter($html) ?? '',
                    app(DocumentMergeData::class)->forCase($quote->case),
                    escape: true,
                ))->all(),
                'expired' => $quote->valid_until !== null && $quote->valid_until->copy()->endOfDay()->isPast(),
                'acceptedAt' => $quote->acceptedOn(),
                'acceptance' => $acceptance($quote, null),
            ],
        ]);
    }

    public function calculate(Request $request, Quote $quote): JsonResponse
    {
        return response()->json(QuoteFigures::choice($quote->loadMissing(['items', 'paymentStages']), $request));
    }

    public function viewed(Request $request, Quote $quote, RecordDocumentView $record): HttpResponse
    {
        $record($request, $quote, 'link');

        return response()->noContent();
    }

    public function showcase(Quote $quote, int $index): StreamedResponse
    {
        $path = $quote->showcasePaths()[$index] ?? null;

        abort_if($path === null, 404);

        return Storage::disk('documents')->response($path);
    }

    public function image(Quote $quote, string $item): StreamedResponse
    {
        $path = $quote->items->firstWhere('public_id', $item)?->image_path;

        abort_if($path === null, 404);

        return Storage::disk('documents')->response($path);
    }

    public function accept(Request $request, Quote $quote, AcceptQuote $accept, PortalSettings $settings): RedirectResponse
    {
        abort_unless($this->acceptable($quote, $settings), 404);

        $open = $quote->status !== QuoteStatus::Accepted;

        $validated = $request->validate([
            'hours' => ['nullable', 'integer', 'min:0'],
            'items' => ['array'],
            'items.*' => ['string'],
            'signature' => ['required', 'string', 'max:255'],
            'terms' => Rule::when(LegalTexts::attachedUrls() !== [], ['accepted']),
        ], [
            'terms.accepted' => __('portal.quote_terms_required'),
            'signature.required' => __('portal.quote_signature_required'),
        ]);

        $accept(
            $quote,
            $quote->recipientContact,
            (string) $request->ip(),
            $validated['hours'] ?? null,
            $validated['items'] ?? [],
            signature: $validated['signature'],
            userAgent: $request->userAgent(),
            via: 'share_link',
        );

        return $open ? back()->with(ReadQuoteAcceptance::FLASH, [
            'quote' => $quote->public_id,
            'mailed' => filled($quote->recipientContact->email),
        ]) : back();
    }

    private function acceptable(Quote $quote, PortalSettings $settings): bool
    {
        return $quote->recipientContact !== null && $settings->acceptQuotesEnabled($quote->recipientContact);
    }
}
