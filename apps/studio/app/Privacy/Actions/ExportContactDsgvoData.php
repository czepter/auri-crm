<?php

namespace App\Privacy\Actions;

use App\Automation\Models\AutomationRun;
use App\Automation\Models\WorkflowDraft;
use App\Catalog\Models\ServiceSuggestion;
use App\Contracts\Models\Contract;
use App\Contracts\Models\ContractSignature;
use App\Contracts\Models\ContractSigner;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\FormFieldType;
use App\Crm\Models\ClientCase;
use App\Crm\Models\ClientDeepLink;
use App\Crm\Models\Contact;
use App\Crm\Models\ContactConsent;
use App\Crm\Models\FormAnswer;
use App\Crm\Models\FormInstanceFile;
use App\Crm\Models\Shoot;
use App\Crm\Models\Task;
use App\Crm\Models\Voucher;
use App\Documents\Models\LegacyDocument;
use App\Engagement\Models\InboundMessage;
use App\Engagement\Models\Message;
use App\Engagement\Models\Thread;
use App\Engagement\Models\ThreadParticipant;
use App\Gallery\Models\AssetComment;
use App\Gallery\Models\AssetFavorite;
use App\Gallery\Models\AssetHide;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryEmailVerification;
use App\Gallery\Models\GalleryGuest;
use App\Gallery\Models\GalleryList;
use App\Gallery\Models\GalleryListItem;
use App\Gallery\Models\GalleryPrereleaseSignup;
use App\Gallery\Models\GalleryVersion;
use App\Gallery\Models\GalleryView;
use App\Gallery\Models\PrivateAsset;
use App\Media\Models\DownloadEvent;
use App\Models\AuditLog;
use App\Notifications\Models\InAppNotification;
use App\Notifications\Models\NotificationPreference;
use App\Payments\Models\CreditNoteDraft;
use App\Payments\Models\Invoice;
use App\Payments\Models\InvoiceDraft;
use App\Payments\Models\PaymentInstallment;
use App\Portal\Models\ClientAccess;
use App\Portal\Models\EmailChange;
use App\Privacy\Models\DsgvoRequest;
use App\Quotes\Models\QuoteAcceptance;
use Illuminate\Database\Eloquent\Builder;

/**
 * X-04's read half: everything the studio holds about one Contact, walked
 * out from the same fan-out App\Privacy\Actions\EraseContactDsgvo purges —
 * every table one belongs to the other, kept in sync on purpose. public_id
 * only, everywhere: no internal id ever leaves this array, the same rule
 * every Inertia prop in this app already follows.
 *
 * A shared project (a partner, a planner, a payer) exposes only this
 * contact's own messages and their own place in a thread — never another
 * contact's public_id or words. Their data is theirs to ask for separately
 * (GDPR Art. 15(4): a subject-access request must not adversely affect the
 * rights of others).
 *
 * gallery_prerelease_signups is matched by address, not by a foreign key —
 * see GalleryPrereleaseSignup's own docblock for why it carries no
 * contact_id at all. A row here is always pending (a notified or
 * pre-release-stopped one deletes itself, same source), so this can only
 * ever show "still waiting", never a history of past ones.
 */
class ExportContactDsgvoData
{
    public function __invoke(Contact $contact): array
    {
        $normalizedEmail = filled($contact->email) ? mb_strtolower(trim($contact->email)) : null;

        $guests = $normalizedEmail === null
            ? collect()
            : GalleryGuest::query()
                ->whereRaw('lower(trim(email)) = ?', [$normalizedEmail])
                ->with('gallery')
                ->orderBy('id')
                ->get();

        $attachedCases = $contact->cases()->withPivot('role')->with('galleries:id,case_id,public_id')->get();
        $attachedCaseIds = $attachedCases->pluck('id');
        $soleCaseIds = $attachedCases
            ->filter(fn (ClientCase $project) => ! $project->contacts()->whereKeyNot($contact->id)->exists())
            ->pluck('id')
            ->values();

        $guestPairs = $guests->map(fn (GalleryGuest $guest) => [$guest->gallery_id, $guest->identifier]);

        if ($normalizedEmail !== null) {
            $attachedCases->flatMap->galleries->each(function (Gallery $gallery) use ($normalizedEmail, &$guestPairs) {
                $guestPairs->push([$gallery->id, GalleryGuest::identifierFor($gallery, $normalizedEmail)]);
            });
        }

        $guestMatches = $guestPairs
            ->unique(fn (array $pair) => "{$pair[0]}:{$pair[1]}")
            ->map(fn (array $pair) => [
                GalleryVersion::query()->where('gallery_id', $pair[0])->pluck('id')->all(),
                $pair[1],
            ])
            ->filter(fn (array $pair) => $pair[0] !== [])
            ->values();

        return [
            'contact' => [
                'id' => $contact->public_id,
                'name' => $contact->name,
                'email' => $contact->email,
                'phone' => $contact->phone,
                'social_profiles' => $contact->social_profiles,
                'street' => $contact->street,
                'postcode' => $contact->postcode,
                'city' => $contact->city,
                'portal_overrides' => $contact->portal_overrides,
                'portal_access_revoked_at' => $contact->portal_access_revoked_at?->toIso8601String(),
                'dsgvo_erased_at' => $contact->dsgvo_erased_at?->toIso8601String(),
                'created_at' => $contact->created_at?->toIso8601String(),
            ],
            'projects' => $attachedCases
                ->map(fn (ClientCase $project) => $this->case($project, $contact))
                ->values()
                ->all(),
            'legacy_documents' => LegacyDocument::query()
                ->where('contact_id', $contact->id)
                ->orderBy('id')
                ->get()
                ->map(fn (LegacyDocument $document) => [
                    'id' => $document->public_id,
                    'type' => $document->type->value,
                    'number' => $document->number,
                    'issued_on' => $document->issued_on->toDateString(),
                    'amount' => $document->amount,
                    'note' => $document->note,
                    'file_name' => $document->file_name,
                    'created_at' => $document->created_at?->toIso8601String(),
                ])->all(),
            'invoices' => Invoice::query()
                ->where('contact_id', $contact->id)
                ->with(['installments', 'creditNotes'])
                ->orderBy('issued_at')
                ->get()
                ->map(fn (Invoice $invoice) => [
                    'number' => $invoice->number,
                    'issued_on' => $invoice->issued_at->toDateString(),
                    'amount' => $invoice->amount(),
                    'status' => $invoice->status(),
                    'file_name' => $invoice->file_name,
                    'credit_notes' => $invoice->creditNotes->map(fn ($note) => [
                        'number' => $note->number,
                        'issued_on' => $note->issued_at->toDateString(),
                        'amount' => (int) $note->amount,
                        'refund_amount' => $note->effectiveRefundAmount(),
                        'file_name' => $note->file_name,
                    ])->all(),
                ])->all(),
            'invoice_drafts' => InvoiceDraft::query()
                ->where(fn ($q) => $q
                    ->where('contact_id', $contact->id)
                    ->when($normalizedEmail !== null, fn ($q) => $q->orWhereRaw(
                        "lower(trim(payload->'contact'->>'email')) = ?",
                        [$normalizedEmail]
                    ))
                    ->when($soleCaseIds->isNotEmpty(), fn ($q) => $q->orWhere(
                        fn ($sole) => $sole->whereIn('case_id', $soleCaseIds)->whereNull('contact_id')
                    )))
                ->with('case')
                ->orderBy('id')
                ->get()
                ->filter(fn (InvoiceDraft $draft) => $this->invoiceDraftBelongsToContact($draft, $contact, $normalizedEmail))
                ->map(fn (InvoiceDraft $draft) => [
                    'id' => $draft->public_id,
                    'project' => $draft->case?->public_id,
                    'due_on' => $draft->payload['due_on'] ?? null,
                    'issued_on' => $draft->payload['issued_on'] ?? null,
                    'contact' => $draft->payload['contact'] ?? null,
                    'intro' => $draft->payload['intro'] ?? null,
                    'outro' => $draft->payload['outro'] ?? null,
                    'items' => collect($draft->payload['items'] ?? [])->map(fn (array $item) => [
                        'title' => $item['title'] ?? null,
                        'description' => $item['description'] ?? null,
                        'quantity' => $item['quantity'] ?? null,
                        'unit_price' => $item['unit_price'] ?? null,
                    ])->all(),
                    'created_at' => $draft->created_at?->toIso8601String(),
                    'updated_at' => $draft->updated_at?->toIso8601String(),
                ])->values()->all(),
            'credit_note_drafts' => CreditNoteDraft::query()
                ->whereHas('invoice', fn ($invoice) => $invoice
                    ->where('contact_id', $contact->id)
                    ->when($soleCaseIds->isNotEmpty(), fn ($q) => $q->orWhereIn('case_id', $soleCaseIds)))
                ->with('invoice')
                ->orderBy('id')
                ->get()
                ->map(fn (CreditNoteDraft $draft) => [
                    'id' => $draft->public_id,
                    'invoice' => $draft->invoice?->number,
                    'reason' => $draft->payload['reason'] ?? null,
                    'intro' => $draft->payload['intro'] ?? null,
                    'outro' => $draft->payload['outro'] ?? null,
                    'created_at' => $draft->created_at?->toIso8601String(),
                    'updated_at' => $draft->updated_at?->toIso8601String(),
                ])->all(),
            'threads' => Thread::query()
                ->visible()
                ->where(fn (Builder $q) => $q
                    ->whereHas('participants', fn (Builder $p) => $p->where('contact_id', $contact->id))
                    ->orWhereHas('messages', fn (Builder $m) => $m->where('contact_id', $contact->id)))
                ->where(fn (Builder $q) => $q
                    ->whereNull('case_id')
                    ->when(
                        $attachedCaseIds->isNotEmpty(),
                        fn (Builder $q) => $q->orWhereNotIn('case_id', $attachedCaseIds),
                        fn (Builder $q) => $q->orWhereNotNull('case_id'),
                    ))
                ->orderBy('id')
                ->get()
                ->map(fn (Thread $thread) => $this->thread($thread, $contact, attached: false))
                ->all(),
            'inbound_messages' => InboundMessage::query()
                ->where(fn ($q) => $q->where('contact_id', $contact->id)
                    ->when($normalizedEmail !== null, fn ($q) => $q->orWhereRaw('lower(from_address) = ?', [$normalizedEmail])))
                ->orderBy('id')
                ->get()
                ->map(fn (InboundMessage $message) => [
                    'id' => $message->public_id,
                    'from_address' => $message->from_address,
                    'to_address' => $message->to_address,
                    'subject' => $message->subject,
                    'body' => $message->body,
                    'state' => $message->state?->value,
                    'created_at' => $message->created_at?->toIso8601String(),
                ])->all(),
            'tasks' => Task::query()
                ->where('contact_id', $contact->id)
                ->where(fn (Builder $q) => $q
                    ->whereNull('case_id')
                    ->when(
                        $attachedCaseIds->isNotEmpty(),
                        fn (Builder $q) => $q->orWhereNotIn('case_id', $attachedCaseIds),
                        fn (Builder $q) => $q->orWhereNotNull('case_id'),
                    ))
                ->orderBy('id')
                ->get()
                ->map(fn (Task $task) => [
                    'id' => $task->public_id,
                    'title' => $task->title,
                    'description' => $task->description,
                    'due_on' => $task->due_on?->toDateString(),
                    'completed_at' => $task->completed_at?->toIso8601String(),
                    'created_at' => $task->created_at?->toIso8601String(),
                ])->all(),
            'form_answers' => FormAnswer::query()
                ->where('contact_id', $contact->id)
                ->with('formInstanceField')
                ->get()
                ->map(fn (FormAnswer $answer) => [
                    'label' => $answer->formInstanceField?->label,
                    'value' => $answer->value,
                    'created_at' => $answer->created_at?->toIso8601String(),
                ])->all(),
            'form_instance_files' => FormInstanceFile::query()
                ->where('contact_id', $contact->id)
                ->with('formInstanceField')
                ->orderBy('id')
                ->get()
                ->map(fn (FormInstanceFile $file) => [
                    'id' => $file->public_id,
                    'label' => $file->formInstanceField?->label,
                    'name' => $file->name,
                    'mime' => $file->mime,
                    'size' => $file->size,
                    'created_at' => $file->created_at?->toIso8601String(),
                ])->all(),
            'gallery_lists' => GalleryList::query()
                ->where(fn (Builder $q) => $q
                    ->where('contact_id', $contact->id)
                    ->orWhere('sent_by_contact_id', $contact->id))
                ->with(['gallery', 'items'])
                ->orderBy('id')
                ->get()
                ->map(function (GalleryList $list) use ($contact): array {
                    $noteBelongsToContact = $list->sent_by_contact_id === $contact->id
                        || ($list->contact_id === $contact->id && $list->sent_by_contact_id === null);

                    return [
                        'id' => $list->public_id,
                        'gallery' => $list->gallery?->public_id,
                        'name' => $list->name,
                        'is_album' => $list->is_album,
                        'sent_at' => $list->sent_at?->toIso8601String(),
                        'sent_by' => $list->sent_by_contact_id === $contact->id ? $contact->public_id : null,
                        'submitted_note' => $noteBelongsToContact ? $list->submitted_note : null,
                        'accepted_at' => $list->accepted_at?->toIso8601String(),
                        'reopened_at' => $list->reopened_at?->toIso8601String(),
                        'created_at' => $list->created_at?->toIso8601String(),
                        'items' => $list->items->map(fn (GalleryListItem $item) => [
                            'id' => $item->public_id,
                            'asset_key' => $item->asset_key,
                            'position' => $item->position,
                        ])->all(),
                    ];
                })->all(),
            'gallery_guests' => $guests->map(fn (GalleryGuest $guest) => [
                'id' => $guest->public_id,
                'gallery' => $guest->gallery?->public_id,
                'email' => $guest->email,
                'name' => $guest->name,
                'confirmed_at' => $guest->confirmed_at?->toIso8601String(),
                'created_at' => $guest->created_at?->toIso8601String(),
            ])->all(),
            'asset_comments' => AssetComment::query()
                ->where(function ($q) use ($contact, $guestMatches) {
                    $q->where('contact_id', $contact->id);
                    foreach ($guestMatches as [$versionIds, $identifier]) {
                        $q->orWhere(fn ($gq) => $gq->whereNull('contact_id')
                            ->whereIn('gallery_version_id', $versionIds)
                            ->where('guest_identifier', $identifier));
                    }
                })
                ->orderBy('id')
                ->get()
                ->map(fn (AssetComment $comment) => [
                    'id' => $comment->public_id,
                    'asset_key' => $comment->asset_key,
                    'author_name' => $comment->author_name,
                    'body' => $comment->body,
                    'created_at' => $comment->created_at?->toIso8601String(),
                ])->all(),
            'asset_favorites' => AssetFavorite::query()
                ->where(function ($q) use ($contact, $guestMatches) {
                    $q->where('contact_id', $contact->id);
                    foreach ($guestMatches as [$versionIds, $identifier]) {
                        $q->orWhere(fn ($gq) => $gq->whereNull('contact_id')
                            ->whereIn('gallery_version_id', $versionIds)
                            ->where('guest_identifier', $identifier));
                    }
                })
                ->orderBy('id')
                ->get()
                ->map(fn (AssetFavorite $favorite) => [
                    'id' => $favorite->public_id,
                    'asset_key' => $favorite->asset_key,
                    'created_at' => $favorite->created_at?->toIso8601String(),
                ])->all(),
            'asset_hides' => AssetHide::query()
                ->where('contact_id', $contact->id)
                ->with('gallery')
                ->orderBy('id')
                ->get()
                ->map(fn (AssetHide $hide) => [
                    'id' => $hide->public_id,
                    'gallery' => $hide->gallery?->public_id,
                    'asset_key' => $hide->asset_key,
                    'created_at' => $hide->created_at?->toIso8601String(),
                ])->all(),
            'private_assets' => PrivateAsset::query()
                ->where('contact_id', $contact->id)
                ->with('gallery')
                ->orderBy('id')
                ->get()
                ->map(fn (PrivateAsset $asset) => [
                    'id' => $asset->public_id,
                    'gallery' => $asset->gallery?->public_id,
                    'asset_key' => $asset->asset_key,
                    'set_by' => $asset->set_by,
                    'created_at' => $asset->created_at?->toIso8601String(),
                ])->all(),
            'download_events' => DownloadEvent::query()
                ->where(function ($q) use ($contact, $guestMatches) {
                    $q->where('requester_identifier', 'client-'.$contact->id);
                    foreach ($guestMatches as [$versionIds, $identifier]) {
                        $q->orWhere(fn ($dq) => $dq
                            ->whereIn('gallery_version_id', $versionIds)
                            ->where('requester_identifier', $identifier));
                    }
                })
                ->orderBy('id')
                ->get()
                ->map(fn (DownloadEvent $event) => [
                    'id' => $event->public_id,
                    'asset_key' => $event->asset_key,
                    'ip' => $event->ip,
                    'request_date' => $event->request_date?->toDateString(),
                    'created_at' => $event->created_at?->toIso8601String(),
                ])->all(),
            'workflow_drafts' => WorkflowDraft::query()
                ->where(fn ($q) => $q
                    ->whereJsonContains('contact_ids', $contact->id)
                    ->when($soleCaseIds->isNotEmpty(), fn ($q) => $q->orWhereIn('case_id', $soleCaseIds)))
                ->orderBy('id')
                ->get()
                ->filter(fn (WorkflowDraft $draft) => $draft->contact_ids === null
                    || $draft->contact_ids === []
                    || in_array($contact->id, $draft->contact_ids, true))
                ->map(fn (WorkflowDraft $draft) => [
                    'id' => $draft->public_id,
                    'channel' => $draft->channel,
                    'subject' => $draft->subject,
                    'body' => $draft->body,
                    'status' => $draft->status,
                    'created_at' => $draft->created_at?->toIso8601String(),
                ])->values()->all(),
            'automation_runs' => AutomationRun::query()
                ->where(function (Builder $q) use ($contact, $soleCaseIds) {
                    $q->whereJsonContains('contact_ids', $contact->id)
                        ->orWhereHasMorph(
                            'anchorable',
                            [PaymentInstallment::class],
                            fn (Builder $rate) => $rate->whereHas('invoice', fn (Builder $invoice) => $invoice->where('contact_id', $contact->id)),
                        );

                    if ($soleCaseIds->isNotEmpty()) {
                        $q->orWhereHasMorph(
                            'anchorable',
                            [ClientCase::class, Shoot::class, Gallery::class, Task::class, PaymentInstallment::class],
                            fn (Builder $anchor, string $type) => match ($type) {
                                ClientCase::class => $anchor->whereIn('id', $soleCaseIds),
                                PaymentInstallment::class => $anchor->where(fn (Builder $rate) => $rate
                                    ->whereHas('plan', fn (Builder $plan) => $plan->whereIn('case_id', $soleCaseIds))
                                    ->orWhereHas('invoice', fn (Builder $invoice) => $invoice->whereIn('case_id', $soleCaseIds))),
                                default => $anchor->whereIn('case_id', $soleCaseIds),
                            },
                        );
                    }
                })
                ->orderBy('id')
                ->get()
                ->filter(fn (AutomationRun $run) => $run->contact_ids === null
                    || $run->contact_ids === []
                    || in_array($contact->id, $run->contact_ids, true))
                ->map(fn (AutomationRun $run) => [
                    'id' => $run->public_id,
                    'status' => $run->status?->value,
                    'subject' => $run->subject,
                    'body' => $run->body,
                    'fired_at' => $run->fired_at?->toIso8601String(),
                ])->values()->all(),
            'gallery_views' => GalleryView::query()
                ->where('contact_id', $contact->id)
                ->with('gallery')
                ->get()
                ->map(fn (GalleryView $view) => [
                    'gallery' => $view->gallery?->public_id,
                    'viewed_on' => $view->viewed_on?->toDateString(),
                ])->all(),
            'gallery_email_verifications' => $normalizedEmail === null ? [] : GalleryEmailVerification::query()
                ->whereRaw('lower(trim(email)) = ?', [$normalizedEmail])
                ->with('gallery')
                ->orderBy('id')
                ->get()
                ->map(fn (GalleryEmailVerification $verification) => [
                    'id' => $verification->public_id,
                    'gallery' => $verification->gallery?->public_id,
                    'email' => $verification->email,
                    'pending_name' => $verification->pending_name,
                    'expires_at' => $verification->expires_at?->toIso8601String(),
                    'consumed_at' => $verification->consumed_at?->toIso8601String(),
                    'created_at' => $verification->created_at?->toIso8601String(),
                ])->all(),
            'contact_consents' => ContactConsent::query()
                ->where('contact_id', $contact->id)
                ->orderBy('id')
                ->get()
                ->map(fn (ContactConsent $consent) => [
                    'purpose' => $consent->purpose?->value,
                    'status' => $consent->status?->value,
                    'source' => $consent->source?->value,
                    'recorded_at' => $consent->recorded_at?->toIso8601String(),
                ])->all(),
            'contract_signatures' => ContractSignature::query()
                ->where('contact_id', $contact->id)
                ->with('contract')
                ->orderBy('id')
                ->get()
                ->map(fn (ContractSignature $signature) => [
                    'id' => $signature->public_id,
                    'contract' => $signature->contract?->public_id,
                    'typed_name' => $signature->typed_name,
                    'consented_at' => $signature->consented_at?->toIso8601String(),
                    'document_sha256' => $signature->document_sha256,
                    'contract_template_version' => $signature->contract_template_version,
                    'ip_address' => $signature->ip_address,
                    'user_agent' => $signature->user_agent,
                ])->all(),
            'contract_signers' => ContractSigner::query()
                ->where('contact_id', $contact->id)
                ->with('contract')
                ->orderBy('id')
                ->get()
                ->map(fn (ContractSigner $signer) => [
                    'id' => $signer->public_id,
                    'contract' => $signer->contract?->public_id,
                    'signed_at' => $signer->signed_at?->toIso8601String(),
                    'reminded_at' => $signer->reminded_at?->toIso8601String(),
                    'created_at' => $signer->created_at?->toIso8601String(),
                ])->all(),
            'contact_email_changes' => EmailChange::query()
                ->where('contact_id', $contact->id)
                ->orderBy('id')
                ->get()
                ->map(fn (EmailChange $change) => [
                    'id' => $change->public_id,
                    'new_email' => $change->new_email,
                    'expires_at' => $change->expires_at?->toIso8601String(),
                    'consumed_at' => $change->consumed_at?->toIso8601String(),
                    'created_at' => $change->created_at?->toIso8601String(),
                ])->all(),
            'dsgvo_requests' => DsgvoRequest::query()
                ->where('contact_id', $contact->id)
                ->orderBy('id')
                ->get()
                ->map(fn (DsgvoRequest $request) => [
                    'id' => $request->public_id,
                    'kind' => $request->kind,
                    'handled_at' => $request->handled_at?->toIso8601String(),
                    'created_at' => $request->created_at?->toIso8601String(),
                ])->all(),
            'vouchers' => Voucher::query()
                ->where(fn ($q) => $q
                    ->where('buyer_contact_id', $contact->id)
                    ->orWhere('recipient_contact_id', $contact->id))
                ->with('case')
                ->orderBy('id')
                ->get()
                ->map(fn (Voucher $voucher) => [
                    'id' => $voucher->public_id,
                    'project' => $voucher->case?->public_id,
                    'role' => $voucher->buyer_contact_id === $contact->id
                        ? ($voucher->recipient_contact_id === $contact->id ? 'buyer_and_recipient' : 'buyer')
                        : 'recipient',
                    'value_cents' => $voucher->value_cents,
                    'issued_on' => $voucher->issued_on?->toDateString(),
                    'expires_on' => $voucher->expires_on?->toDateString(),
                    'redeemed_at' => $voucher->redeemed_at?->toIso8601String(),
                ])->all(),
            'client_deep_links' => ClientDeepLink::query()
                ->where('contact_id', $contact->id)
                ->get()
                ->map(fn (ClientDeepLink $link) => [
                    'id' => $link->public_id,
                    'target' => $link->target->value,
                    'expires_at' => $link->expires_at?->toIso8601String(),
                    'revoked_at' => $link->revoked_at?->toIso8601String(),
                    'last_used_at' => $link->last_used_at?->toIso8601String(),
                    'created_at' => $link->created_at?->toIso8601String(),
                ])->all(),
            'quote_acceptances' => QuoteAcceptance::query()
                ->where('contact_id', $contact->id)
                ->get()
                ->map(fn (QuoteAcceptance $acceptance) => [
                    'quote_number' => $acceptance->quote_number,
                    'revision' => $acceptance->revision,
                    'accepted_at' => $acceptance->accepted_at->toIso8601String(),
                    'signature_name' => $acceptance->signature_name,
                    'via' => $acceptance->via,
                    'ip' => $acceptance->ip,
                    'user_agent' => $acceptance->user_agent,
                ])->all(),
            'client_accesses' => ClientAccess::query()
                ->where('contact_id', $contact->id)
                ->get()
                ->map(fn (ClientAccess $access) => [
                    'id' => $access->public_id,
                    'requested_ip' => $access->requested_ip,
                    'expires_at' => $access->expires_at?->toIso8601String(),
                    'consumed_at' => $access->consumed_at?->toIso8601String(),
                    'created_at' => $access->created_at?->toIso8601String(),
                ])->all(),
            // $contact->email is null once dsgvo_erased_at is set (this
            // export stays reachable for an already-erased contact — see
            // ContactDsgvoController::export(), which unlike erase() itself
            // carries no such guard), and there is no address left to match.
            // Was das Studio dieser Person vorgeschlagen hat, samt Satz.
            'service_suggestions' => ServiceSuggestion::query()
                ->where('contact_id', $contact->id)
                ->with('package')
                ->get()
                ->map(fn (ServiceSuggestion $suggestion) => [
                    'id' => $suggestion->public_id,
                    'package' => $suggestion->package?->name,
                    'note' => $suggestion->note,
                    'created_at' => $suggestion->created_at?->toIso8601String(),
                ])->all(),
            'gallery_prerelease_signups' => $contact->email === null ? [] : GalleryPrereleaseSignup::query()
                ->where('email', GalleryPrereleaseSignup::normalizeEmail($contact->email))
                ->with('gallery')
                ->get()
                ->map(fn (GalleryPrereleaseSignup $signup) => [
                    'gallery' => $signup->gallery?->public_id,
                    'gallery_title' => $signup->gallery?->title,
                    'created_at' => $signup->created_at?->toIso8601String(),
                ])->all(),
            'api_tokens' => $contact->tokens()->get()->map(fn ($token) => [
                'name' => $token->name,
                'last_used_at' => $token->last_used_at?->toIso8601String(),
                'created_at' => $token->created_at?->toIso8601String(),
            ])->all(),
            'notifications' => InAppNotification::query()
                ->where('notifiable_type', Contact::class)
                ->where('notifiable_id', $contact->id)
                ->get()
                ->map(fn (InAppNotification $n) => [
                    'type' => $n->type,
                    'data' => $n->data,
                    'read_at' => $n->read_at?->toIso8601String(),
                    'created_at' => $n->created_at?->toIso8601String(),
                ])->all(),
            'notification_preferences' => NotificationPreference::query()
                ->where('notifiable_type', Contact::class)
                ->where('notifiable_id', $contact->id)
                ->get()
                ->map(fn (NotificationPreference $p) => [
                    'notification_class' => $p->notification_class,
                    'channel' => $p->channel,
                    'enabled' => $p->enabled,
                ])->all(),
            // AuditLogger::record only ever writes a Contact's identity as its
            // opaque public_id (see AcceptQuote) — these rows
            // are the append-only trail F-06 requires and are never purged by
            // erasure, so exporting them as-is leaks nothing erasure would
            // not already have made unresolvable.
            'audit_log' => AuditLog::query()
                ->where(function ($rows) use ($contact) {
                    foreach ($this->mergedInto($contact) as $publicId) {
                        $rows->orWhere('subject', $publicId)->orWhere('context->contact', $publicId);
                    }
                })
                ->orderBy('created_at')
                ->get()
                ->map(fn (AuditLog $log) => [
                    'event' => $log->event,
                    'context' => $log->context,
                    'created_at' => $log->created_at?->toIso8601String(),
                ])->all(),
        ];
    }

    private function invoiceDraftBelongsToContact(InvoiceDraft $draft, Contact $contact, ?string $normalizedEmail): bool
    {
        if ($draft->contact_id !== null) {
            return $draft->contact_id === $contact->id;
        }

        $recipient = is_array($draft->payload['contact'] ?? null) ? $draft->payload['contact'] : [];
        $recipientEmail = filled($recipient['email'] ?? null) ? mb_strtolower(trim((string) $recipient['email'])) : null;

        if ($recipientEmail !== null) {
            return $normalizedEmail !== null && $recipientEmail === $normalizedEmail;
        }

        $recipientName = filled($recipient['name'] ?? null) ? mb_strtolower(trim((string) $recipient['name'])) : null;
        $contactName = filled($contact->name) ? mb_strtolower(trim($contact->name)) : null;

        if ($recipientName !== null && ($contactName === null || $recipientName !== $contactName)) {
            return false;
        }

        foreach (['street', 'postcode', 'city'] as $field) {
            if (filled($recipient[$field] ?? null)) {
                $expected = filled($contact->{$field}) ? mb_strtolower(trim((string) $contact->{$field})) : null;

                if ($expected === null || mb_strtolower(trim((string) $recipient[$field])) !== $expected) {
                    return false;
                }
            }
        }

        return true;
    }

    /** @return list<string> The contact's public id and those of every contact merged into it, transitively. */
    private function mergedInto(Contact $contact): array
    {
        $ids = [$contact->public_id];

        for ($queue = $ids; $queue !== [];) {
            $queue = AuditLog::query()
                ->where('event', 'contact.merged')
                ->whereIn('subject', $queue)
                ->pluck('context')
                ->map(fn ($context) => $context['duplicate'])
                ->diff($ids)->values()->all();

            $ids = [...$ids, ...$queue];
        }

        return $ids;
    }

    private function case(ClientCase $project, Contact $contact): array
    {
        $shared = $project->contacts()->whereKeyNot($contact->id)->exists();

        return [
            'id' => $project->public_id,
            'name' => $project->name,
            'type' => $project->type?->key,
            'type_other' => $shared ? null : $project->type_other,
            'role' => $project->pivot->role,
            'lead' => $project->lead ? [
                'source' => $project->lead->source?->value,
                'source_other' => $shared ? null : $project->lead->source_other,
                'captured_via' => $shared ? null : $project->lead->captured_via?->value,
                'captured_via_other' => $shared ? null : $project->lead->captured_via_other,
                'stage' => $project->lead->stage?->key,
                'inquiry_text' => $shared && $project->pivot->role !== CaseContactRole::Primary->value
                    ? null
                    : $project->lead->inquiry_text,
                'stage_entered_at' => $project->lead->stage_entered_at?->toIso8601String(),
            ] : null,
            'booked_at' => $project->booked_at?->toIso8601String(),
            'booked_via' => $project->booked_via?->value,
            'close_reason' => $shared ? null : $project->close_reason,
            'field_values' => $shared ? null : $project->field_values,
            'payment_plan' => $project->paymentPlan ? [
                'total' => $project->paymentPlan->total,
                'reference' => $project->paymentPlan->reference,
                'installments' => $project->paymentPlan->installments->map(fn ($i) => [
                    'amount' => $i->amount,
                    'due_on' => $i->due_on?->toIso8601String(),
                    'status' => $i->status?->value,
                    'paid_on' => $i->paid_on?->toIso8601String(),
                ])->all(),
            ] : null,
            'shoots' => $project->shoots->map(fn ($shoot) => [
                'id' => $shoot->public_id,
                'kind' => $shoot->kind,
                'label' => $shoot->label,
                'date' => $shoot->date?->toIso8601String(),
                'venue' => $shoot->venue(),
                'status' => $shoot->status?->key,
                'cancelled_reason' => $shared ? null : $shoot->cancelled_reason,
                'timeline' => $shoot->timeline->map(fn ($t) => [
                    'time' => $t->time, 'title' => $t->title, 'location' => $t->location, 'note' => $t->note,
                ])->all(),
                'shot_list' => $shoot->shotListItems->map(fn ($item) => [
                    'label' => $item->label, 'checked_off_at' => $item->checked_off_at?->toIso8601String(),
                ])->all(),
            ])->all(),
            'tasks' => $project->tasks
                ->reject(fn (Task $task) => $shared && $task->contact_id !== null && $task->contact_id !== $contact->id)
                ->map(fn ($task) => [
                    'title' => $task->title,
                    'description' => ($shared && $task->contact_id !== $contact->id) ? null : $task->description,
                    'due_on' => $task->due_on?->toIso8601String(),
                    'completed_at' => $task->completed_at?->toIso8601String(),
                ])->values()->all(),
            'notes' => $shared ? [] : $project->notes->map(fn ($note) => [
                'body' => $note->body, 'created_at' => $note->created_at?->toIso8601String(),
            ])->all(),
            'contracts' => $project->contracts
                ->when($shared, fn ($contracts) => $contracts->filter(
                    fn (Contract $contract) => $contract->signers()->where('contact_id', $contact->id)->exists()
                        || $contract->signature()->where('contact_id', $contact->id)->exists()
                ))
                ->map(fn (Contract $contract) => [
                    'id' => $contract->public_id,
                    'version' => $contract->version,
                    'state' => $contract->state?->value,
                    'body' => $shared ? null : $contract->body,
                    'sent_at' => $contract->sent_at?->toIso8601String(),
                    'sign_deadline_on' => $contract->sign_deadline_on?->toDateString(),
                    'rendered_at' => $contract->rendered_at?->toIso8601String(),
                ])->values()->all(),
            'quotes' => $project->quotes->map(fn ($quote) => [
                'id' => $quote->public_id,
                'status' => $quote->status?->value,
                'total' => $quote->subtotal(),
                'sent_at' => $quote->sent_at?->toIso8601String(),
                'accepted_at' => $quote->accepted_by_contact_id === $contact->id ? $quote->accepted_at?->toIso8601String() : null,
                'accepted_ip' => $quote->accepted_by_contact_id === $contact->id ? $quote->accepted_ip : null,
                'recipient' => $quote->recipient_contact_id === $contact->id ? [
                    'street' => $quote->recipient_street,
                    'postcode' => $quote->recipient_postcode,
                    'city' => $quote->recipient_city,
                ] : null,
                'file_name' => $quote->file_name,
                'items' => $quote->items->map(fn ($item) => [
                    'title' => $item->title, 'quantity' => $item->quantity, 'unit_price' => $item->unit_price,
                ])->all(),
            ])->all(),
            'galleries' => $project->galleries->map(fn ($gallery) => [
                'id' => $gallery->public_id,
                'title' => $gallery->title,
                'is_external' => $gallery->is_external,
                'versions' => $gallery->versions->map(fn ($version) => [
                    'version' => $version->version,
                    'published_at' => $version->published_at?->toIso8601String(),
                    'asset_count' => is_array($version->assets) ? count($version->assets) : 0,
                ])->all(),
            ])->all(),
            'form_instances' => $project->formInstances->map(fn ($instance) => [
                'name' => $instance->name,
                'fields' => $instance->fields->where('type', '!=', FormFieldType::Section)->map(fn ($field) => [
                    'label' => $field->label,
                    'answer' => ($shared && $field->currentAnswer?->contact_id !== $contact->id)
                        ? null
                        : $field->currentAnswer?->value,
                ])->values()->all(),
            ])->all(),
            'threads' => $project->threads
                ->reject(fn (Thread $thread) => $thread->isUnsentOnly())
                ->filter(fn (Thread $thread) => ! $shared
                    || $thread->participants()->where('contact_id', $contact->id)->exists()
                    || $thread->messages()->where('contact_id', $contact->id)->exists())
                ->map(fn (Thread $thread) => $this->thread($thread, $contact, attached: true, shared: $shared))
                ->values()
                ->all(),
        ];
    }

    private function thread(Thread $thread, Contact $contact, bool $attached = true, bool $shared = true): array
    {
        $participant = ThreadParticipant::query()
            ->where('thread_id', $thread->id)
            ->where('contact_id', $contact->id)
            ->first();

        $messages = match (true) {
            $participant !== null => Message::query()->visibleToParticipant($participant)->orderBy('id')->get(),
            ! $attached => $thread->messages()->where('contact_id', $contact->id)->orderBy('id')->get(),
            ! $shared || $thread->messages()->where('contact_id', $contact->id)->exists() => $thread->messages()
                ->where(fn (Builder $q) => $q->whereNull('delivery_state')->orWhere('delivery_state', '!=', 'sending'))
                ->orderBy('id')->get(),
            default => collect(),
        };

        return [
            'id' => $thread->public_id,
            'subject' => $thread->subject,
            'messages' => $messages
                // Only this contact's own words and the studio's replies —
                // never another contact's message (see class docblock).
                ->filter(fn (Message $m) => $m->contact_id === $contact->id || $m->author_id !== null)
                ->map(fn (Message $m) => [
                    'from' => $m->contact_id !== null ? 'contact' : 'staff',
                    'subject' => $m->subject,
                    'body' => $m->body,
                    'created_at' => $m->created_at?->toIso8601String(),
                ])->values()->all(),
        ];
    }
}
