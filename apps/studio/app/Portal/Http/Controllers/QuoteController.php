<?php

namespace App\Portal\Http\Controllers;

use App\Crm\Enums\DeepLinkTarget;
use App\Crm\Models\ClientCase;
use App\Crm\Models\ClientDeepLink;
use App\Crm\Models\Contact;
use App\Documents\Actions\RecordDocumentView;
use App\Documents\Support\DocumentMergeData;
use App\Documents\Support\InlineHtmlSanitizer;
use App\Documents\Support\MergeFieldResolver;
use App\Http\Controllers\Controller;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Portal\Screens\ReadQuoteAcceptance;
use App\Portal\Support\LegalTexts;
use App\Portal\Support\LinkedCase;
use App\Portal\Support\PortalSettings;
use App\Quotes\Actions\AcceptQuote;
use App\Quotes\Data\QuoteData;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Support\QuoteFigures;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The client's read of the quote Q-06 sent, and this story's own accept
 * action beside it. Project::latestQuote() is what both actions ask —
 * Q-04/Q-06's own frozen snapshot, never re-derived from the tenant's live
 * settings — so what renders here is exactly the document a client is
 * accepting.
 *
 * Asks Contact::visibleProjects() the same question ContractController does,
 * so a project the contact is not on and one the studio has not made
 * portal_visible fail identically, as a 404 rather than a 403.
 */
class QuoteController extends Controller
{
    public function show(Request $request, string $case): Response
    {
        $contact = auth('portal')->user();

        $found = $contact->visibleProjects()->where('cases.public_id', $case)
            ->with(['primaryShoot', 'paymentPlan.installments'])
            ->firstOrFail();

        return $this->page($request, $found, [
            'showSwitcher' => $contact->visibleProjects()->count() > 1,
            'project' => [
                'id' => $found->public_id,
                'name' => $found->name,
                'date' => $found->primaryShoot?->date?->format('Y-m-d'),
                'venue' => $found->primaryShoot?->venue(),
                'href' => "/projekte/{$found->public_id}",
            ],
            // Per stage, in plan order: the accepted quote shows which of its own rates are settled.
            'stagePaid' => ($found->paymentPlan?->installments ?? collect())
                ->reject->isCancelled()->sortBy('sort_order')
                ->filter(fn ($installment) => $installment->quoteGroupKey() === $found->latestQuote?->id)
                ->map(fn ($installment) => $installment->status === PaymentInstallmentStatus::Paid)
                ->values()->all(),
        ], $contact);
    }

    public function showLinked(Request $request, ClientDeepLink $link): Response
    {
        $case = LinkedCase::for($link, DeepLinkTarget::Quote);
        abort_if($case->latestQuote === null, 404);
        $base = "/link/{$link->public_id}/angebot";

        return $this->page($request, $case, [
            'showSwitcher' => false,
            'project' => ['id' => $case->public_id, 'name' => $case->name],
            'acceptUrl' => "{$base}/annehmen",
            'imageUrlBase' => $base,
        ], null);
    }

    public function calculate(Request $request, string $case): JsonResponse
    {
        $found = auth('portal')->user()->visibleProjects()->where('cases.public_id', $case)->firstOrFail();

        return $this->figures($request, $found);
    }

    public function calculateLinked(Request $request, ClientDeepLink $link): JsonResponse
    {
        return $this->figures($request, LinkedCase::for($link, DeepLinkTarget::Quote));
    }

    private function figures(Request $request, ClientCase $found): JsonResponse
    {
        abort_if($found->latestQuote === null, 404);

        return response()->json(QuoteFigures::choice($found->latestQuote->loadMissing(['items', 'paymentStages']), $request));
    }

    /** Without $payer the page belongs to a mail link: no invoices. */
    private function page(Request $request, ClientCase $found, array $props, ?Contact $payer): Response
    {
        $contact = auth('portal')->user();
        $quote = $found->loadMissing(['latestQuote.items', 'latestQuote.predecessor', 'latestQuote.paymentStages'])->latestQuote;

        if ($quote !== null) {
            app(RecordDocumentView::class)($request, $quote, 'portal');
        }

        return Inertia::render('Quotes/Show', [
            'contact' => ['name' => $contact->name],
            ...$props,
            // T-08's own switch (default off): the affordance half of "accept
            // quotes online", the accept() route below is the authorisation
            // half via `portal.capability:accept_quotes`. Never hides an
            // already-accepted quote — only the button that would accept one.
            'canAccept' => app(PortalSettings::class)->acceptQuotesEnabled($contact),
            'quote' => $quote === null ? null : [
                ...QuoteData::forPortal($quote)->toArray(),
                // #480: the letter as the client reads it — fields filled, escaped.
                ...collect(['intro' => $quote->intro, 'outro' => $quote->outro])->map(fn (?string $html) => MergeFieldResolver::resolve(
                    InlineHtmlSanitizer::letter($html) ?? '',
                    app(DocumentMergeData::class)->forCase($quote->case),
                    escape: true,
                ))->all(),
                // Display only — see AcceptQuote for the re-check this
                // flag has no say over. A stale tab keeps reading whatever
                // it rendered; the server never trusts it back.
                'expired' => $quote->valid_until !== null && $quote->valid_until->copy()->endOfDay()->isPast(),
                'acceptedAt' => $quote->status === QuoteStatus::Accepted ? $quote->acceptedOn() : null,
                'acceptance' => app(ReadQuoteAcceptance::class)($quote, $payer),
            ],
        ]);
    }

    /**
     * Q-10: the picture on a block's tile, as the client sees it. Served
     * through the project the contact may see rather than by path: the file
     * itself lives beside every other tenant's under catalog/, and a
     * guessable filename in a URL would be the whole access rule.
     */
    /** Q-10: eine Kachel des Reglerrasters, ueber denselben Weg wie image() darunter. */
    public function showcase(string $case, int $index): StreamedResponse
    {
        $contact = auth('portal')->user();

        $found = $contact->visibleProjects()->where('cases.public_id', $case)->firstOrFail();

        return $this->picture($found->latestQuote?->showcasePaths()[$index] ?? null);
    }

    public function showcaseLinked(ClientDeepLink $link, int $index): StreamedResponse
    {
        return $this->picture(LinkedCase::for($link, DeepLinkTarget::Quote)->latestQuote?->showcasePaths()[$index] ?? null);
    }

    public function image(string $case, string $item): StreamedResponse
    {
        $contact = auth('portal')->user();

        $found = $contact->visibleProjects()->where('cases.public_id', $case)
            ->with('latestQuote.items')
            ->firstOrFail();

        return $this->picture($found->latestQuote?->items->firstWhere('public_id', $item)?->image_path);
    }

    public function imageLinked(ClientDeepLink $link, string $item): StreamedResponse
    {
        return $this->picture(LinkedCase::for($link, DeepLinkTarget::Quote)->latestQuote?->items->firstWhere('public_id', $item)?->image_path);
    }

    private function picture(?string $path): StreamedResponse
    {
        abort_if($path === null, 404);

        return Storage::disk('documents')->response($path);
    }

    /**
     * The submit. AcceptQuote re-reads status and valid_until off the row
     * fetched fresh by this request — never off what the earlier GET above
     * handed the screen — so a quote invalidated in the gap between the two
     * requests is refused here regardless of what was on screen.
     */
    public function accept(Request $request, string $case, AcceptQuote $accept): RedirectResponse
    {
        $found = auth('portal')->user()->visibleProjects()->where('cases.public_id', $case)->firstOrFail();

        return $this->submit($request, $found, $accept);
    }

    public function acceptLinked(Request $request, ClientDeepLink $link, AcceptQuote $accept): RedirectResponse
    {
        return $this->submit($request, LinkedCase::for($link, DeepLinkTarget::Quote), $accept);
    }

    private function submit(Request $request, ClientCase $found, AcceptQuote $accept): RedirectResponse
    {
        $contact = auth('portal')->user();

        abort_if($found->latestQuote === null, 404);

        $open = $found->latestQuote->status !== QuoteStatus::Accepted;

        // Q-12: a proposal, not a decision. AcceptQuote checks the hours
        // against the quote's own bounds and refuses a line the studio never
        // made switchable — validating the shape here would only be a second
        // place to keep those rules.
        $validated = $request->validate([
            'hours' => ['nullable', 'integer', 'min:0'],
            'items' => ['array'],
            'items.*' => ['string'],
            'signature' => ['required', 'string', 'max:255'],
            // The acceptance stands in for a contract, so the AGB are part of
            // it wherever the studio attaches any.
            'terms' => Rule::when(LegalTexts::attachedUrls() !== [], ['accepted']),
        ], [
            'terms.accepted' => __('portal.quote_terms_required'),
            'signature.required' => __('portal.quote_signature_required'),
        ]);

        $accept(
            $found->latestQuote,
            $contact,
            (string) $request->ip(),
            $validated['hours'] ?? null,
            $validated['items'] ?? [],
            signature: $validated['signature'],
            userAgent: $request->userAgent(),
            via: session('portal_session_via') === 'deep_link' ? 'deep_link' : 'sign_in',
        );

        // A doubled submit finds the quote accepted and sends no second mail.
        return $open ? back()->with(ReadQuoteAcceptance::FLASH, [
            'quote' => $found->latestQuote->public_id,
            'mailed' => filled($contact->email),
        ]) : back();
    }
}
