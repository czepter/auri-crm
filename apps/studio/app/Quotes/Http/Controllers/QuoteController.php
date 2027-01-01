<?php

namespace App\Quotes\Http\Controllers;

use App\Catalog\Actions\SavePackage;
use App\Catalog\Models\CatalogItem;
use App\Catalog\Models\Package;
use App\Crm\Actions\BookCase;
use App\Crm\Data\CaseSuggestionData;
use App\Crm\Data\IssuedDeepLink;
use App\Crm\Enums\DeepLinkTarget;
use App\Crm\Models\ClientCase;
use App\Crm\Models\ClientDeepLink;
use App\Crm\Models\Shoot;
use App\Crm\Support\MailRecipient;
use App\Documents\Data\DocumentViewData;
use App\Documents\Data\MailTemplateData;
use App\Documents\Models\DocumentTemplate;
use App\Documents\Support\InlineHtmlSanitizer;
use App\Documents\Support\MergeFieldVocabulary;
use App\Documents\Support\OriginalDownload;
use App\Enums\Capability;
use App\Http\Controllers\Controller;
use App\Models\StudioSettings;
use App\Notifications\Support\MailPreview;
use App\Payments\Actions\RevokeStudioAcceptance;
use App\Payments\Data\PaymentPlanData;
use App\Payments\Support\QuotePayments;
use App\Quotes\Actions\AcceptQuoteByStudio;
use App\Quotes\Actions\AdoptQuoteRecipient;
use App\Quotes\Actions\CreatePackageFromQuote;
use App\Quotes\Actions\CreateQuote;
use App\Quotes\Actions\DeleteQuote;
use App\Quotes\Actions\DuplicateQuote;
use App\Quotes\Actions\ExtendQuoteValidity;
use App\Quotes\Actions\FollowUpQuote;
use App\Quotes\Actions\MarkQuoteSent;
use App\Quotes\Actions\RenderQuotePdf;
use App\Quotes\Actions\SendQuote;
use App\Quotes\Actions\UpdateQuote;
use App\Quotes\Data\QuoteAcceptanceData;
use App\Quotes\Data\QuoteData;
use App\Quotes\Data\QuoteRowData;
use App\Quotes\Enums\PricingMode;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuoteItem;
use App\Quotes\Models\QuotePaymentStage;
use App\Quotes\Notifications\QuoteFollowUp;
use App\Quotes\Notifications\QuoteSent;
use App\Quotes\Screens\ReadQuoteReminder;
use App\Quotes\Screens\ReadQuoteWorkspace;
use App\Quotes\Support\QuoteTimeline;
use App\Settings\Data\PortalSettingsData;
use App\Settings\Data\StudioSettingsData;
use App\Settings\Support\StudioReadiness;
use App\Support\AuditLogger;
use App\Support\LiveUpdate;
use App\Tax\Data\TaxContext;
use App\Tax\Enums\TaxCategory;
use App\Tax\Support\TaxRates;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterval;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class QuoteController extends Controller
{
    /** Every quote across every project, newest first — the sidebar's own Angebote entry. */
    public function index(Request $request): InertiaResponse
    {
        $viewer = $request->user('staff');
        abort_unless($viewer->can(Capability::ManageQuotes->value), 403);

        $quotes = Quote::query()
            ->whereHas('case', fn ($query) => $query->visibleTo($viewer))
            ->with(['case.contacts', 'items'])
            ->latest()
            ->get();

        return Inertia::render('Quotes/Index', [
            'quotes' => LiveUpdate::live(QuoteRowData::collect($quotes->map(QuoteRowData::fromModel(...)))),
            'canUpload' => $viewer->can(Capability::ManageContracts->value),
        ]);
    }

    /**
     * One quote on its own screen, reached from the overview — the same
     * QuoteWorkspace the project's Angebote tab renders, scoped to just this
     * quote rather than the project's whole list and its "new quote" tool.
     */
    public function show(Request $request, Quote $quote, ReadQuoteWorkspace $workspace): InertiaResponse
    {
        $viewer = $request->user('staff');
        $this->authorize('view', $quote->case);

        $quote->loadMissing(['items', 'predecessor', 'paymentStages', 'case', 'recipientContact']);

        if ($quote->isImported()) {
            $plannedReminder = app(ReadQuoteReminder::class)($quote);

            return Inertia::render('Quotes/Show', [
                'projectId' => $quote->case->public_id,
                'projectName' => LiveUpdate::live($quote->case->name),
                'projectIsBooked' => LiveUpdate::live($quote->case->isBooked()),
                'canManageQuotes' => false,
                'canManagePaymentPlan' => false,
                'paymentPlan' => null,
                'packages' => [],
                'catalogItems' => [],
                'contacts' => [],
                'canManageCatalog' => false,
                'vatSettings' => ['mode' => 'standard', 'rate' => (int) $quote->vat_rate, 'note' => null],
                'quotes' => LiveUpdate::live([QuoteData::fromModel($quote)]),
                'recipientName' => LiveUpdate::live($quote->case->primaryContact()?->name),
                'views' => [],
                'timeline' => [],
                'plannedReminder' => null,
                'acceptances' => [],
                'canManageImport' => LiveUpdate::live($viewer->can('manageContracts', $quote->case)),
            ]);
        }

        $plan = $viewer->can('managePaymentPlan', $quote->case) ? $quote->case->paymentPlan : null;
        $rateOffer = $plan === null ? null : collect(QuotePayments::offers($plan))->firstWhere('id', $quote->public_id);

        $plannedReminder = app(ReadQuoteReminder::class)($quote);

        return Inertia::render('Quotes/Show', [
            'projectId' => $quote->case->public_id,
            'projectName' => LiveUpdate::live($quote->case->name),
            'projectIsBooked' => LiveUpdate::live($quote->case->isBooked()),
            'canManageQuotes' => LiveUpdate::live($viewer->can('manageQuotes', $quote->case)),
            // The payment plan is the project's, not this one quote's — it
            // stays on the Angebote tab, not in this quote's own capsule.
            'canManagePaymentPlan' => false,
            'paymentPlan' => null,
            // AURIC-444: rates this accepted quote does not have yet.
            'rateOffer' => LiveUpdate::live($rateOffer),
            // While the existing rates could mean several quotes, the studio picks one.
            'rateChoice' => LiveUpdate::live($rateOffer !== null && QuotePayments::unclear($plan)
                ? PaymentPlanData::fromModel($plan, hints: true)
                : null),
            ...array_map(LiveUpdate::live(...), Arr::only($workspace($quote->case, $viewer), ['packages', 'catalogItems', 'contacts', 'canManageCatalog', 'vatSettings'])),
            'quotes' => LiveUpdate::live([QuoteData::fromModel($quote)]),
            // QuoteData carries the recipient only as a contact id (the
            // editor's own preselect value) — this screen has no editor
            // beside it to resolve that id into a name, so it needs the
            // name itself.
            'recipientName' => LiveUpdate::live($quote->recipientContact?->name),
            'views' => LiveUpdate::live($quote->views()->latest('viewed_at')->get()->map(DocumentViewData::fromModel(...))),
            'plannedReminder' => LiveUpdate::live($plannedReminder),
            'timeline' => LiveUpdate::live((new QuoteTimeline)(
                $quote,
                $plannedReminder === null ? null : CarbonImmutable::parse($plannedReminder['at']),
            )),
            'acceptances' => LiveUpdate::live($quote->acceptances()->latest('accepted_at')->latest('id')->get()->map(QuoteAcceptanceData::fromModel(...))),
        ]);
    }

    /**
     * The compose screen QuoteActions.vue's "Per E-Mail senden" opens into
     * instead of firing the send off blind — subject and message here ride
     * along to send() as plain request input, never stored on the quote
     * itself (Q-06 already freezes everything that is).
     */
    public function compose(Request $request, Quote $quote): InertiaResponse|RedirectResponse
    {
        $this->authorize('manageQuotes', $quote->case);
        abort_if($quote->isImported(), 404);

        // send()'s LiveUpdate event makes the tab still on this screen reload
        // it before the redirect lands; a 404 there paints over the project
        // page. reflash(): this request must not eat send()'s toast.
        if ($quote->status !== QuoteStatus::Draft) {
            $request->session()->reflash();

            return redirect("/auftraege/{$quote->case->public_id}");
        }

        $quote->loadMissing(['items', 'case']);
        $recipient = MailRecipient::primaryOf($quote->case, QuoteSent::class);
        $contact = $recipient->contact;
        $blocker = $recipient->blocker ?? ($contact === null ? null : QuoteSent::blocker($quote, $contact));
        $defaults = QuoteSent::defaults($quote);
        // Stands in for the link SendQuote issues, so the preview has the button without minting a token.
        $link = $blocker === null && $contact !== null
            ? new IssuedDeepLink(rtrim(config('portal.url'), '/').'/link', ClientDeepLink::expiryFor(DeepLinkTarget::Quote, $quote->case))
            : null;

        return Inertia::render('Quotes/Send', [
            'projectId' => $quote->case->public_id,
            'quote' => QuoteData::fromModel($quote),
            'recipientName' => $contact?->name ?? '',
            'recipientEmail' => $contact?->email ?? '',
            'blocker' => $blocker,
            'subject' => $defaults['subject'],
            'message' => $defaults['message'],
            'mailTemplates' => MailTemplateData::forCompose($quote->case->primaryShoot?->kind, QuoteSent::mergeData($quote)),
            'mergeFields' => $this->mergeFields(),
            'shootKinds' => Shoot::kindSuggestions(),
            'occasion' => 'quote_sent',
            'mailHtml' => MailPreview::html(new QuoteSent($quote, null, MailPreview::MESSAGE, $link), $contact ?? (object) []),
        ]);
    }

    public function followUpForm(Quote $quote): InertiaResponse
    {
        $this->authorize('manageQuotes', $quote->case);
        abort_if($quote->isImported(), 404);
        abort_unless($quote->status === QuoteStatus::Sent, 404);

        $quote->loadMissing(['items', 'case']);
        $recipient = MailRecipient::primaryOf($quote->case, QuoteFollowUp::class);
        $contact = $recipient->contact;
        $blocker = $recipient->blocker ?? ($contact === null ? null : QuoteFollowUp::blocker($quote, $contact));
        $defaults = QuoteFollowUp::defaults($quote);
        // Same stand-in as compose(): FollowUpQuote issues the real link.
        $link = $blocker === null && $contact !== null
            ? new IssuedDeepLink(rtrim(config('portal.url'), '/').'/link', ClientDeepLink::expiryFor(DeepLinkTarget::Quote, $quote->case))
            : null;

        return Inertia::render('Quotes/Send', [
            'projectId' => $quote->case->public_id,
            'quote' => QuoteData::fromModel($quote),
            'recipientName' => $contact?->name ?? '',
            'recipientEmail' => $contact?->email ?? '',
            'blocker' => $blocker,
            'subject' => $defaults['subject'],
            'message' => $defaults['message'],
            'mailHtml' => MailPreview::html(new QuoteFollowUp($quote, $defaults['subject'], MailPreview::MESSAGE, $link), $contact ?? (object) []),
            'followUp' => true,
            'mailTemplates' => MailTemplateData::forCompose($quote->case->primaryShoot?->kind, QuoteSent::mergeData($quote)),
            'shootKinds' => Shoot::kindSuggestions(),
            'occasion' => 'quote_follow_up',
            'mergeFields' => $this->mergeFields(),
        ]);
    }

    public function followUp(Request $request, Quote $quote, FollowUpQuote $followUp): RedirectResponse
    {
        $this->authorize('manageQuotes', $quote->case);
        abort_if($quote->isImported(), 404);
        abort_unless($quote->status === QuoteStatus::Sent, 404);

        $validated = $request->validate([
            'subject' => ['required', 'string', 'max:255'],
            'message' => ['required', 'string'],
        ]);

        $followUp($quote, auth('staff')->user(), $validated['subject'], $validated['message']);

        return redirect("/anfragen/{$quote->case->public_id}")->with('status', __('quotes.followed_up'));
    }

    public function extendValidity(Request $request, Quote $quote, ExtendQuoteValidity $extend): RedirectResponse
    {
        $this->authorize('manageQuotes', $quote->case);
        abort_if($quote->isImported(), 404);

        $validated = $request->validate([
            'valid_until' => ['required', 'date_format:Y-m-d'],
            'expected_valid_until' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ]);

        $extend(
            $quote,
            $validated['valid_until'],
            auth('staff')->user(),
            array_key_exists('expected_valid_until', $validated),
            $validated['expected_valid_until'] ?? null,
        );

        return back();
    }

    /** The Übersicht's wizard: the project or inquiry first, then the workspace its Angebote tab shows. */
    public function create(Request $request, ReadQuoteWorkspace $workspace): InertiaResponse
    {
        $viewer = $request->user('staff');
        abort_unless($viewer->can(Capability::ManageQuotes->value), 403);

        $case = $request->filled('projekt')
            ? ClientCase::query()->visibleTo($viewer)->where('public_id', $request->query('projekt'))->first()
            : null;

        return Inertia::render('Quotes/Create', [
            'project' => $case ? CaseSuggestionData::fromModel($case) : null,
            'studioSettings' => StudioSettingsData::current(),
            // Mit dem ersten Angebot geht ein Portal-Link hinaus; was das
            // Impressum trägt, muss vorher stehen. Die Widerrufsbelehrung hält
            // keinen Entwurf auf: wer sie nicht hinterlegen darf, schreibt weiter.
            'missingBusinessData' => array_values(array_diff(
                app(StudioReadiness::class)->missingForQuote(),
                $viewer->can(Capability::ManageSettings->value) ? [] : ['widerruf'],
            )),
            'portalSettings' => PortalSettingsData::current(),
            'legalTemplates' => DocumentTemplate::legalChoices(),
            ...array_map(LiveUpdate::live(...), $case
                ? Arr::except($workspace($case, $viewer), 'paymentPlan')
                : [
                    'quotes' => [], 'packages' => [], 'catalogItems' => [], 'contacts' => [], 'canManageCatalog' => false,
                    'vatSettings' => ['mode' => StudioSettings::current()->vat_mode, 'rate' => TaxContext::for(now())->rate(TaxCategory::Standard), 'note' => StudioSettings::current()->vat_note],
                ]),
        ]);
    }

    public function store(Request $request, ClientCase $case, CreateQuote $create): RedirectResponse
    {
        $this->authorize('manageQuotes', $case);

        $validated = $request->validate([
            'valid_until' => ['nullable', 'date'],
            // Scoped to active packages here rather than left to a 404 from
            // firstOrFail(): a deactivated package dropping out of what a new
            // quote may start from (Package::scopeActive()) is a validation
            // fact about this form's input, not a missing-record error.
            'package' => ['nullable', 'string', Rule::exists('packages', 'public_id')->where('is_active', true)],
            'addendum_to' => ['nullable', 'string'],
        ]);

        // Der Nachtrag lässt seinen Vorgänger angenommen, anders als die
        // Revision, die ihn auf superseded setzt (ReviseQuote).
        $predecessor = ! empty($validated['addendum_to'])
            ? $case->quotes()->own()->where('public_id', $validated['addendum_to'])
                ->where('status', QuoteStatus::Accepted)->firstOrFail()
            : null;

        $create(
            $case,
            actor: auth('staff')->user(),
            validUntil: $validated['valid_until'] ?? null,
            package: ! empty($validated['package']) ? Package::findActive($validated['package']) : null,
            predecessor: $predecessor,
        );

        return back();
    }

    public function update(Request $request, Quote $quote, UpdateQuote $save): RedirectResponse
    {
        $this->authorize('manageQuotes', $quote->case);
        abort_if($quote->isImported(), 404);

        $validated = $request->validate([...UpdateQuote::rules(), 'items.*.remember' => ['boolean']]);

        // Der Schlüssel kommt nur mit, wenn der Bildschirm das Häkchen
        // gerendert hat. Kommt er trotzdem, ist das kein Bedienschritt, den
        // man still verwerfen darf.
        if (collect($validated['items'] ?? [])->contains(fn (array $item) => array_key_exists('remember', $item))
            && Gate::denies('create', Package::class)) {
            abort(403);
        }

        $save($quote, $validated);

        $this->syncCatalog($validated['items'] ?? []);

        AuditLogger::recordThrottled(
            event: 'quote.updated',
            within: CarbonInterval::minutes(15),
            actor: auth('staff')->user(),
            subject: $quote->public_id,
            projectId: $quote->case_id,
        );

        return back();
    }

    /**
     * Q-10: die Schaufensterbilder dieses Angebots — das Raster hinter dem
     * Regler. Vom Paket vorbelegt (SeedQuoteFromPackage), hier für dieses
     * eine Angebot überschrieben.
     */
    public function storeShowcase(Request $request, Quote $quote): RedirectResponse
    {
        abort_if($quote->isImported(), 404);
        $this->authorize('manageQuotes', $quote->case);

        $request->validate(['image' => ['required', 'file', 'mimes:png,jpg,jpeg', 'max:4096']]);

        $quote->addShowcaseImage($request->file('image'));

        return back();
    }

    public function destroyShowcase(Quote $quote, int $index): RedirectResponse
    {
        abort_if($quote->isImported(), 404);
        $this->authorize('manageQuotes', $quote->case);

        $quote->removeShowcaseImage($index);

        return back();
    }

    /** Indiziert statt benannt, dieselbe Regel wie itemImage() darunter. */
    public function showcase(Quote $quote, int $index): StreamedResponse
    {
        $this->authorize('view', $quote->case);
        abort_if($quote->isImported(), 404);

        $path = $quote->showcasePaths()[$index] ?? null;

        abort_if($path === null, 404);

        return Storage::disk('documents')->response($path);
    }

    /**
     * Q-14: das kopierte Bild einer Baustein-Zeile, für die Anzeige im
     * Editor. Über die Zeile aufgelöst und nicht über den Pfad — dieselbe
     * Regel, die update() oben trägt.
     */
    public function itemImage(Quote $quote, QuoteItem $quoteItem): StreamedResponse
    {
        $this->authorize('view', $quote->case);
        abort_if($quote->isImported(), 404);

        abort_unless($quoteItem->quote_id === $quote->id && $quoteItem->image_path !== null, 404);

        return Storage::disk('documents')->response($quoteItem->image_path);
    }

    /**
     * Zwei Prüfungen, weil zwei Dinge berührt werden. Heute hält jede Rolle
     * beides — getrennt geprüft wird aus dem Grund, den PackagePolicy nennt:
     * P6/I-01 gibt Token gegen einzelne Fähigkeiten aus.
     *
     * Bei jedem Status verfügbar, nicht nur beim Entwurf: gelesen wird nur,
     * und das brauchbarste Paket ist das angenommene Angebot.
     */
    public function saveAsPackage(Request $request, Quote $quote, CreatePackageFromQuote $create): RedirectResponse
    {
        $this->authorize('manageQuotes', $quote->case);
        abort_if($quote->isImported(), 404);
        $this->authorize('create', Package::class);

        $validated = $request->validate(['name' => ['required', 'string', 'max:255']]);

        // Am Namen, weil das Formular kein zweites Feld hat, an dem eine
        // Meldung stehen könnte.
        if ($quote->items->isEmpty()) {
            throw ValidationException::withMessages(['name' => __('quotes.emptyPackage')]);
        }

        $package = $create($quote, $validated['name']);

        AuditLogger::record(
            event: 'package.created',
            actor: auth('staff')->user(),
            context: ['name' => $package->name, 'source' => 'quote'],
            subject: $package->public_id,
        );

        return back();
    }

    /**
     * Die Zeile kommt aus dem Entwurf statt per id: eine gerade eingefügte
     * Position hat bis zum nächsten Laden noch keine.
     */
    public function saveItemAsPackage(Request $request, Quote $quote, SavePackage $save): RedirectResponse
    {
        $this->authorize('manageQuotes', $quote->case);
        $this->authorize('create', Package::class);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'item' => ['required', 'array'],
            ...collect(SavePackage::rules())
                ->filter(fn ($rule, string $key) => str_starts_with($key, 'items.*.') && $key !== 'items.*.id')
                ->mapWithKeys(fn ($rule, string $key) => [str_replace('items.*.', 'item.', $key) => $rule])
                ->all(),
        ]);

        $package = $save(new Package, ['name' => $validated['name'], 'items' => [$validated['item']]]);

        AuditLogger::record(
            event: 'package.created',
            actor: auth('staff')->user(),
            context: ['name' => $package->name, 'source' => 'quote_item'],
            subject: $package->public_id,
        );

        return back();
    }

    /**
     * Q-06's state change: allocates the number, snapshots the VAT and the
     * already-computed amounts, and sends the client mail — all of
     * SendQuote::__invoke(), audit logging included, so nothing repeats here.
     */
    public function send(Request $request, Quote $quote, SendQuote $send): RedirectResponse
    {
        $this->authorize('manageQuotes', $quote->case);

        // Both optional: a caller posting straight here without going
        // through compose() (tests included) sends neither, and SendQuote
        // falls back to QuoteSent's own defaults exactly as before.
        $validated = $request->validate([
            'subject' => ['nullable', 'string', 'max:255'],
            'message' => ['nullable', 'string'],
        ]);

        $send($quote, auth('staff')->user(), null, $validated['subject'] ?? null, $validated['message'] ?? null);

        return redirect("/auftraege/{$quote->case->public_id}")->with('status', __('quotes.sent'));
    }

    /**
     * T-11: delivered by the studio itself (WhatsApp, their own mail
     * client) — same MarkQuoteSent state change as send(), channel 'self',
     * no notification.
     */
    public function markSent(Quote $quote, MarkQuoteSent $mark): RedirectResponse
    {
        $this->authorize('manageQuotes', $quote->case);

        $mark($quote, 'self', auth('staff')->user());

        return back();
    }

    public function markAccepted(Quote $quote, AcceptQuoteByStudio $accept, BookCase $book): RedirectResponse
    {
        $this->authorize('manageQuotes', $quote->case);
        abort_if($quote->isImported(), 404);

        $accept($quote, auth('staff')->user());

        // Every role manages quotes, but booking is Admin-only (StaffRole):
        // the yes is recorded either way, the booking only when this user may book.
        if (Gate::allows('book', $quote->case)) {
            $book($quote->case, auth('staff')->user());
        }

        return back();
    }

    public function revokeAccepted(Quote $quote, RevokeStudioAcceptance $revoke): RedirectResponse
    {
        $this->authorize('manageQuotes', $quote->case);
        abort_if($quote->isImported(), 404);

        $revoke($quote);

        return back();
    }

    /**
     * QuoteActions.vue's split button remembers itself here: whichever of
     * download/copy_link/send_by_mail was reached for last becomes the
     * default next time, on this user rather than a cookie — the same
     * reasoning as LeadBoardController::chooseView().
     */
    public function chooseLastAction(Request $request): RedirectResponse
    {
        $validated = $request->validate(['action' => ['required', 'in:download,copy_link,send_by_mail']]);

        auth('staff')->user()->update(['last_quote_action' => $validated['action']]);

        return back();
    }

    /**
     * A new draft on the same project, carrying this quote's positions and
     * terms — never its history (status, send, vat snapshot, predecessor).
     * Redirects to the copy itself: duplicating is the first step of
     * editing it, not a fire-and-forget like markSent.
     */
    public function duplicate(Quote $quote, DuplicateQuote $duplicate): RedirectResponse
    {
        $this->authorize('manageQuotes', $quote->case);

        $copy = $duplicate($quote, auth('staff')->user());

        return redirect("/angebote/{$copy->public_id}");
    }

    /**
     * Only a draft — Quote::booted() already refuses to write a sent one
     * further, and deleting one that a client has already seen would erase
     * a record they might still hold a copy or a mail of.
     */
    public function destroy(Request $request, Quote $quote, DeleteQuote $delete): RedirectResponse
    {
        $this->authorize('manageQuotes', $quote->case);

        $projectId = $quote->case->public_id;

        try {
            $delete($quote, auth('staff')->user());
        } catch (DomainException) {
            abort(422, 'Nur ein Entwurf lässt sich löschen.');
        }

        return redirect($request->query('back') === 'list' ? '/angebote' : "/auftraege/{$projectId}/angebote");
    }

    /**
     * Schreibt die Anschrift des Angebots in den Kontakt zurück, ohne
     * Request-Body: eine ausgefüllte, aber noch nicht gespeicherte
     * Formularzeile darf den Kontakt nie überschreiben.
     */
    public function adoptRecipient(Quote $quote, AdoptQuoteRecipient $adopt): RedirectResponse
    {
        $this->authorize('manageQuotes', $quote->case);

        abort_if($quote->recipient_contact_id === null, 404);
        $this->authorize('update', $quote->recipientContact);

        $adopt($quote);

        return back();
    }

    /**
     * Das Häkchen ist keine Spalte auf quote_items, sondern die Frage "gibt es
     * einen Katalogeintrag mit diesem Titel". Eine Zeile ohne den Schlüssel
     * stellt die Frage nicht und lässt die Bibliothek unberührt.
     *
     * @param  list<array<string, mixed>>  $items
     */
    private function syncCatalog(array $items): void
    {
        foreach ($items as $item) {
            if (! array_key_exists('remember', $item)) {
                continue;
            }

            if ($item['remember']) {
                CatalogItem::updateOrCreate(
                    ['title' => $item['title']],
                    ['description' => $item['description'] ?? null, 'unit_price' => $item['unit_price'] ?? null, 'tax_category' => $item['tax_category'] ?? TaxCategory::Standard],
                );

                continue;
            }

            CatalogItem::where('title', $item['title'])->delete();
        }
    }

    public function download(Quote $quote, RenderQuotePdf $render): Response
    {
        if ($quote->isImported()) {
            $this->authorize('manageContracts', $quote->case);

            return OriginalDownload::response($quote);
        }

        $this->authorize('manageQuotes', $quote->case);

        return response($render($quote), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.($quote->number ?? $quote->public_id).'.pdf"',
        ]);
    }

    /**
     * The print sheet of a quote as it stands saved — StoredSheetPane's read
     * path, for a quote no draft is re-posting on every keystroke (sent,
     * accepted, superseded). `view` rather than `manageQuotes`: seeing the
     * sheet a client already has needs no write capability.
     */
    public function previewSheet(Quote $quote, RenderQuotePdf $render): Response
    {
        $this->authorize('view', $quote->case);
        abort_if($quote->isImported(), 404);

        $quote->loadMissing(['items', 'paymentStages', 'recipientContact', 'case']);

        if (request()->header('Sec-Fetch-Dest') === 'document') {
            return response()->view('quotes.sheet-frame', [
                'source' => request()->url(),
                'back' => "/angebote/{$quote->public_id}",
            ]);
        }

        return response($render->html($quote), 200, ['Content-Type' => 'text/html']);
    }

    /**
     * Same shape update() validates, on an unsaved copy — every field
     * optional, since the editor posts here on each debounced keystroke of
     * a half-filled draft. Nothing here is written: not to $quote, not to
     * its items or stages, so the live sheet always trails the form and
     * never the stored row.
     */
    public function preview(Request $request, Quote $quote, RenderQuotePdf $render): Response
    {
        $this->authorize('manageQuotes', $quote->case);
        abort_if($quote->isImported(), 404);

        $validated = $request->validate([
            'pricing_mode' => ['nullable', Rule::enum(PricingMode::class)],
            'recipient_street' => ['nullable', 'string', 'max:255'],
            'recipient_postcode' => ['nullable', 'string', 'max:32'],
            'recipient_city' => ['nullable', 'string', 'max:255'],
            'intro' => ['nullable', 'string', 'max:20000'],
            'outro' => ['nullable', 'string', 'max:20000'],
            'discount_type' => ['nullable', 'in:percentage,amount'],
            'discount_value' => ['nullable', 'integer', 'min:1'],
            'discount_hidden' => ['sometimes', 'boolean'],
            'items' => ['array'],
            'items.*.title' => ['nullable', 'string', 'max:255'],
            'items.*.description' => ['nullable', 'string', 'max:2000'],
            'items.*.quantity' => ['nullable', 'integer', 'min:1'],
            'items.*.unit_price' => ['nullable', 'integer'],
            'items.*.discount_type' => ['nullable', 'in:percentage,amount'],
            'items.*.discount_value' => ['nullable', 'integer', 'min:1'],
            'items.*.vat_rate' => ['prohibited'],
            'items.*.tax_category' => ['nullable', Rule::enum(TaxCategory::class)->except(TaxCategory::Zero)],
            'items.*.selectable' => ['sometimes', 'boolean'],
            'items.*.selected' => ['sometimes', 'boolean'],
            'items.*.outcome' => ['nullable', 'string', 'max:255'],
            'hourly_rate' => ['nullable', 'integer', 'min:1'],
            'min_hours' => ['nullable', 'integer', 'min:1', 'max:2000'],
            'max_hours' => ['nullable', 'integer', 'min:1', 'max:2000'],
            'images_per_hour' => ['nullable', 'integer', 'min:1', 'max:2000'],
            'hours' => ['nullable', 'integer', 'min:1', 'max:2000'],
            'time_title' => ['nullable', 'string', 'max:255'],
            'time_description' => ['nullable', 'string', 'max:255'],
            'time_sort_order' => ['nullable', 'integer', 'min:0', 'max:2000'],
            'stages' => ['array'],
            'stages.*.percent' => ['nullable', 'integer', 'min:0', 'max:100'],
            'stages.*.label' => ['nullable', 'string', 'max:255'],
            'stages.*.minimum' => ['nullable', 'integer', 'min:0'],
        ]);

        $preview = new Quote(['case_id' => $quote->case_id]);
        $preview->setRelation('case', $quote->case);
        // Der Name steht am Kontakt, nicht am Formular; die Anschrift kommt
        // aus dem Entwurf, damit das Blatt dem Feld folgt.
        $preview->setRelation('recipientContact', $quote->recipientContact);
        $preview->fill([
            'pricing_mode' => $validated['pricing_mode'] ?? PricingMode::Classic->value,
            'recipient_street' => $validated['recipient_street'] ?? null,
            'recipient_postcode' => $validated['recipient_postcode'] ?? null,
            'recipient_city' => $validated['recipient_city'] ?? null,
            'intro' => InlineHtmlSanitizer::letter($validated['intro'] ?? null),
            'outro' => InlineHtmlSanitizer::letter($validated['outro'] ?? null),
            'discount_type' => $validated['discount_type'] ?? null,
            'discount_value' => $validated['discount_value'] ?? null,
            'discount_hidden' => $validated['discount_hidden'] ?? false,
            'hourly_rate' => $validated['hourly_rate'] ?? null,
            'min_hours' => $validated['min_hours'] ?? null,
            'max_hours' => $validated['max_hours'] ?? null,
            'images_per_hour' => $validated['images_per_hour'] ?? null,
            'hours' => $validated['hours'] ?? null,
            'time_title' => $validated['time_title'] ?? null,
            'time_description' => $validated['time_description'] ?? null,
            'time_sort_order' => $validated['time_sort_order'] ?? 0,
        ]);

        $items = collect($validated['items'] ?? [])->map(function (array $item) {
            $quoteItem = new QuoteItem([
                'title' => $item['title'] ?? '',
                'description' => $item['description'] ?? null,
                'quantity' => $item['quantity'] ?? 1,
                'unit_price' => $item['unit_price'] ?? null,
                'discount_type' => $item['discount_type'] ?? null,
                'discount_value' => $item['discount_value'] ?? null,
                'tax_category' => $item['tax_category'] ?? null,
                'vat_rate' => TaxRates::column(TaxCategory::tryFrom($item['tax_category'] ?? ''), now()),
                'selectable' => $item['selectable'] ?? false,
                'selected' => $item['selected'] ?? false,
                'outcome' => $item['outcome'] ?? null,
            ]);
            $quoteItem->discount_amount = $quoteItem->resolveDiscountAmount();

            return $quoteItem;
        });
        $preview->setRelation('items', $items);

        $preview->setRelation('paymentStages', collect($validated['stages'] ?? [])->map(fn (array $stage) => new QuotePaymentStage([
            'percent' => $stage['percent'] ?? 0,
            'label' => $stage['label'] ?? '',
            'minimum' => $stage['minimum'] ?? 0,
        ])));

        $preview->fill(Quote::computeTotals($items, $preview->discount_type, $preview->discount_value));
        $preview->fill(Quote::computeVat($preview->net, $items));

        return response($render->html($preview), 200, ['Content-Type' => 'text/html']);
    }

    /** @return list<array{path: string, sample: string}> */
    private function mergeFields(): array
    {
        return collect(MergeFieldVocabulary::samples())
            ->map(fn (string $sample, string $path) => ['path' => $path, 'sample' => $sample])
            ->values()
            ->all();
    }
}
