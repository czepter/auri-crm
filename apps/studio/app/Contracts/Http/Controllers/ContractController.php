<?php

namespace App\Contracts\Http\Controllers;

use App\Contracts\Data\ContractData;
use App\Contracts\Enums\ContractState;
use App\Contracts\Enums\ContractStatus;
use App\Contracts\Jobs\RenderContractJob;
use App\Contracts\Models\Contract;
use App\Contracts\Notifications\ContractSent;
use App\Contracts\Support\ClauseCatalog;
use App\Contracts\Support\ContractTimeline;
use App\Crm\Actions\DeriveCasePosition;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Screens\CaseHeaderData;
use App\Crm\Support\MailRecipient;
use App\Documents\Data\DocumentViewData;
use App\Documents\Enums\DocumentTemplateType;
use App\Documents\Models\DocumentTemplate;
use App\Documents\Support\DocumentBlockCatalog;
use App\Documents\Support\InlineHtmlSanitizer;
use App\Documents\Support\MergeFieldVocabulary;
use App\Documents\Support\StarterBlockSerializer;
use App\Http\Controllers\Controller;
use App\Notifications\NotificationService;
use App\Notifications\Support\MailPreview;
use App\Support\AuditLogger;
use App\Support\LiveUpdate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The project's own contract tab: pick a template, edit the wording of the
 * current Fassung in the block editor, send it.
 *
 * A contract is a series of Fassungen, not one render. update() writes into
 * a draft and starts a new Fassung against anything else — the same seam
 * DocumentTemplate::newVersion() is, for the same reason: the Fassung a
 * client signed must keep its wording and its bytes. Which Fassung counts is
 * decided by send() alone (Contract::markSent()), so the signed one stays
 * valid until the replacement actually goes out.
 *
 * show() dispatches RenderContractJob again when it meets a contract with no
 * bytes, which is what stops one whose render was lost from sitting at
 * "wird erstellt" forever. It stays a dispatch: the tab opens now, the PDF
 * lands on the next look.
 */
class ContractController extends Controller
{
    public function show(ClientCase $case): Response
    {
        $this->authorize('view', $case);

        $case->load(['contacts', 'shoots', 'primaryShoot']);

        $versions = $this->versions($case);
        $current = $versions->first();

        if ($current !== null) {
            $this->ensureRendered($current);
        }

        return Inertia::render('Projects/Contract', [
            'header' => LiveUpdate::live(CaseHeaderData::fromCase(
                $case,
                (new DeriveCasePosition)($case),
            )),
            'templates' => LiveUpdate::live(DocumentTemplate::current()->ofType(DocumentTemplateType::Contract)
                ->forShootKind($case->primaryShoot?->kind)
                ->orderBy('name')->get()
                ->map(fn (DocumentTemplate $t) => ['value' => $t->public_id, 'label' => "{$t->name} · v{$t->version}"])
                ->values()),
            'contract' => LiveUpdate::live($current === null ? null : $this->contractData($current, $case)),
            'versions' => LiveUpdate::live($versions->map(fn (Contract $c) => $this->contractData($c, $case))->values()),
            'views' => LiveUpdate::live($current === null ? [] : $current->views->sortByDesc('viewed_at')->map(DocumentViewData::fromModel(...))->values()->all()),
            'timeline' => LiveUpdate::live((new ContractTimeline)($versions)),
            // Only contacts who are not already on the current Fassung — the
            // add-signer select offers what can still be added, nothing else.
            'contacts' => LiveUpdate::live($case->contacts
                ->reject(fn ($contact) => $current?->signers->contains('contact_id', $contact->id) ?? false)
                ->map(fn ($contact) => ['value' => $contact->public_id, 'label' => $contact->name])
                ->values()),
            'palette' => DocumentBlockCatalog::paletteFor(DocumentTemplateType::Contract),
            'clauses' => LiveUpdate::live(ClauseCatalog::forTemplate(
                DocumentTemplate::current()->ofType(DocumentTemplateType::Contract)
                    ->forShootKind($case->primaryShoot?->kind)
                    ->orderBy('name')->first(),
            )),
            'mergeFields' => collect(MergeFieldVocabulary::samples())
                ->map(fn (string $sample, string $path) => ['path' => $path, 'sample' => $sample])
                ->values()->all(),
        ]);
    }

    public function store(Request $request, ClientCase $case): RedirectResponse
    {
        $this->authorize('manageContracts', $case);

        $validated = $request->validate([
            'template' => ['required', 'string'],
            'clauses' => ['nullable', 'array'],
            'clauses.*.title' => ['required_with:clauses', 'string', 'max:200'],
            'clauses.*.text' => ['required_with:clauses', 'string', 'max:10000'],
        ]);

        $template = DocumentTemplate::current()->ofType(DocumentTemplateType::Contract)
            ->where('public_id', $validated['template'])->firstOrFail();

        $escapeClause = static fn (string $value): string => str_replace(
            "\n",
            '<br>',
            htmlspecialchars(str_replace(["\r\n", "\r"], "\n", $value), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        );

        $blocks = isset($validated['clauses'])
            ? InlineHtmlSanitizer::blocks(['blocks' => array_map(
                fn (array $clause) => [
                    'type' => 'clause',
                    'data' => [
                        'title' => $escapeClause($clause['title']),
                        'text' => $escapeClause($clause['text']),
                    ],
                ],
                array_values($validated['clauses']),
            )])
            : null;

        $contract = Contract::create([
            'case_id' => $case->id,
            'contract_template_id' => $template->id,
            'requested_by_id' => auth('staff')->id(),
            'status' => ContractStatus::Pending,
            'state' => ContractState::Draft,
            'version' => $this->nextVersion($case),
            // Der Schnellbau schreibt eine eigene Fassung; ohne ihn bleibt die
            // Vorlage der Wortlaut (Contract::resolvedBody()).
            'body' => $blocks === null ? null : InlineHtmlSanitizer::document(StarterBlockSerializer::toHtml($blocks), keepMergeHref: true),
            'blocks' => $blocks,
        ]);

        RenderContractJob::dispatch($contract)->onQueue('render');

        AuditLogger::record(
            event: 'contract.render_requested',
            actor: auth('staff')->user(),
            context: ['template' => $template->name, 'version' => $template->version],
            subject: $contract->public_id,
            projectId: $case->id,
        );

        return back();
    }

    /**
     * "Fassung sichern". A draft is edited in place; anything else — sent,
     * signed, superseded — is left exactly as it is and the edit becomes the
     * next Fassung, carrying the same signers with their signatures cleared,
     * because a new wording is a new thing to sign.
     */
    public function update(Request $request, Contract $contract): RedirectResponse
    {
        $this->authorize('manageContracts', $contract->case);

        $validated = $request->validate([
            'body' => ['required', 'string', 'max:100000'],
            'blocks' => ['nullable', 'array'],
            'blocks.blocks' => ['nullable', 'array'],
            // Without this rule validated() keeps every block's type and drops
            // its content — see DocumentTemplateController::update().
            'blocks.blocks.*.type' => ['required_with:blocks.blocks', 'string'],
            'blocks.blocks.*.data' => ['nullable', 'array'],
        ]);

        $body = InlineHtmlSanitizer::document($validated['body'], keepMergeHref: true) ?? '';
        $blocks = isset($validated['blocks']) && is_array($validated['blocks'])
            ? InlineHtmlSanitizer::blocks($validated['blocks'])
            : null;

        $saved = $contract->state === ContractState::Draft
            ? tap($contract)->update([
                'body' => $body,
                'blocks' => $blocks,
                'status' => ContractStatus::Pending,
                'artifact_path' => null,
                'rendered_at' => null,
            ])
            : $this->nextFassung($contract, $body, $blocks);

        RenderContractJob::dispatch($saved)->onQueue('render');

        AuditLogger::record(
            event: 'contract.version_saved',
            actor: auth('staff')->user(),
            context: ['version' => $saved->version],
            subject: $saved->public_id,
            projectId: $saved->case_id,
        );

        return back();
    }

    public function compose(Contract $contract): Response
    {
        $this->authorize('manageContracts', $contract->case);

        abort_unless($contract->state === ContractState::Draft, 404);

        [$recipients, $blocker] = $this->recipients($contract);

        return Inertia::render('Contracts/Send', [
            'projectId' => $contract->case->public_id,
            'contractId' => $contract->public_id,
            'recipients' => $recipients
                ->map(fn ($contact) => ['name' => $contact->name, 'email' => $contact->email])
                ->values(),
            'blocker' => $blocker,
            'mailHtml' => MailPreview::html(new ContractSent($contract, '', MailPreview::MESSAGE), $recipients->first() ?? (object) []),
        ]);
    }

    /**
     * Sending is what makes a Fassung the valid one — see Contract::markSent().
     * Mails every signer only when the compose screen posted a subject; a
     * Fassung without signers is sent straight from the tab's button.
     */
    public function send(Request $request, Contract $contract, NotificationService $notifications): RedirectResponse
    {
        $this->authorize('manageContracts', $contract->case);

        abort_unless($contract->state === ContractState::Draft, 422);

        $validated = $request->validate([
            'subject' => ['nullable', 'string', 'max:255'],
            'message' => ['nullable', 'string'],
        ]);

        $mailed = filled($validated['subject'] ?? null);
        [$recipients, $blocker] = $this->recipients($contract);

        if ($mailed && $blocker !== null) {
            throw ValidationException::withMessages(['recipient' => $blocker]);
        }

        $contract->markSent();

        if (! $contract->hasArtifact()) {
            RenderContractJob::dispatch($contract)->onQueue('render');
        }

        AuditLogger::record(
            event: 'contract.sent',
            actor: auth('staff')->user(),
            context: ['version' => $contract->version],
            subject: $contract->public_id,
            projectId: $contract->case_id,
        );

        if (! $mailed) {
            return back();
        }

        foreach ($recipients as $contact) {
            $notifications->send($contact, new ContractSent($contract, $validated['subject'], $validated['message'] ?? null));
        }

        return redirect("/auftraege/{$contract->case->public_id}/vertrag");
    }

    /**
     * The signers a mail reaches, and why none does. Signers are named in
     * the contract, so nobody else stands in for one.
     *
     * @return array{0: Collection<int, Contact>, 1: string|null}
     */
    private function recipients(Contract $contract): array
    {
        $checked = $contract->signers()->with('contact')->get()
            ->pluck('contact')
            ->filter()
            ->map(fn (Contact $contact) => MailRecipient::of($contact, ContractSent::class));
        $reached = $checked->filter(fn (MailRecipient $recipient) => $recipient->blocker === null)->map->contact->values();

        return [$reached, $reached->isEmpty() ? ($checked->first()?->blocker ?? __('crm.noRecipient')) : null];
    }

    /**
     * Serves the artifact RenderContractJob already wrote — nothing here ever
     * touches Gotenberg or the queue. A pending or failed contract has no
     * file yet, so either is a 404 rather than a stand-in PDF.
     *
     * `response()` rather than `download()`: an inline Content-Disposition is
     * what lets the document sit in a bounded `<iframe>` on the screen
     * itself. The "PDF herunterladen" link points at this same URL with an
     * HTML `download` attribute, which saves the file locally regardless.
     */
    public function download(Contract $contract): StreamedResponse
    {
        $this->authorize('view', $contract->case);

        abort_if(! $contract->hasArtifact(), 404);

        return Storage::disk('documents')->response($contract->artifact_path, "vertrag-{$contract->public_id}.pdf");
    }

    /** @return Collection<int, Contract> newest Fassung first */
    private function versions(ClientCase $case)
    {
        return Contract::query()
            ->where('case_id', $case->id)
            ->with(['template', 'signers.contact', 'views'])
            ->orderByDesc('version')
            ->get();
    }

    private function nextVersion(ClientCase $case): int
    {
        return 1 + (int) Contract::query()->where('case_id', $case->id)->max('version');
    }

    /**
     * @param  array<string, mixed>|null  $blocks
     */
    private function nextFassung(Contract $contract, string $body, ?array $blocks): Contract
    {
        return DB::transaction(function () use ($contract, $body, $blocks) {
            $next = Contract::create([
                'case_id' => $contract->case_id,
                'contract_template_id' => $contract->contract_template_id,
                'requested_by_id' => auth('staff')->id(),
                'status' => ContractStatus::Pending,
                'state' => ContractState::Draft,
                'version' => $this->nextVersion($contract->case),
                'body' => $body,
                'blocks' => $blocks,
            ]);

            foreach ($contract->signers as $signer) {
                $next->signers()->create(['contact_id' => $signer->contact_id]);
            }

            return $next;
        });
    }

    /**
     * rescue(), not a bare call: on a sync queue the render runs here, and
     * Gotenberg being down is a contract that is not there yet, not a project
     * tab that will not open.
     */
    private function ensureRendered(Contract $contract): void
    {
        if ($contract->hasArtifact() || $contract->signature()->exists()) {
            return;
        }

        rescue(fn () => Bus::dispatch((new RenderContractJob($contract))->onQueue('render')));
        $contract->refresh();
    }

    /** E-16: die Frist, an der die Automationsregel hängt. */
    public function deadline(Request $request, Contract $contract): RedirectResponse
    {
        $this->authorize('manageContracts', $contract->case);

        $contract->update($request->validate([
            'sign_deadline_on' => ['nullable', 'date'],
        ]));

        return back();
    }

    private function contractData(Contract $contract, ClientCase $case): ContractData
    {
        return ContractData::fromModel(
            $contract,
            "/vertraege/{$contract->public_id}/pdf",
            $case->contacts->mapWithKeys(
                fn ($contact) => [$contact->id => CaseContactRole::tryFrom($contact->pivot->role)]
            )->filter()->all(),
        );
    }
}
