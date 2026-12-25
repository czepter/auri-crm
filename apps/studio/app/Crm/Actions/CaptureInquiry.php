<?php

namespace App\Crm\Actions;

use App\Crm\Data\CaptureInquiryData;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\CaseNameOrigin;
use App\Crm\Enums\StageAnchor;
use App\Crm\Enums\StagePipeline;
use App\Crm\Events\LeadCaptured;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Lead;
use App\Crm\Models\ProjectType;
use App\Crm\Models\Shoot;
use App\Crm\Support\CrmVocabulary;
use App\Enums\WorkflowEventType;
use App\Models\User;
use App\Models\WorkflowEvent;
use App\Support\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Manual entry was P1's only capture path; I-03's "capture lead" endpoint is
 * the second, so every ClientCase, Lead, Contact and Shoot in the system is born
 * here either way.
 *
 * One transaction: a half-created inquiry — a project with no lead, a lead with
 * no shoot — is worse than a rejected one, because nothing downstream expects
 * the gap and nobody would go looking for it.
 *
 * $actor is nullable for the api surface: an ApiToken (I-01) is not a User,
 * so a lead captured through the api carries no captured_by_id — see the
 * migration that dropped that column's NOT NULL for the same reason.
 */
class CaptureInquiry
{
    public function __construct(
        private readonly CrmVocabulary $stages,
        private readonly WriteProjectFieldValues $writeFields,
        private readonly CreateContact $createContact,
    ) {}

    public function __invoke(CaptureInquiryData $data, ?User $actor): ClientCase
    {
        return DB::transaction(function () use ($data, $actor) {
            $contact = $this->resolveContact($data);

            $project = ClientCase::forceCreate([
                'name' => $data->project_name,
                'name_origin' => $this->nameOrigin($data, $contact),
                'type' => $data->type,
                'type_other' => $data->type_other,
                // Off for a stranger (vision §3.1), on for a client the
                // studio already shows its work to — that is this contact's
                // own portal_visible override, not a per-booking decision.
                'portal_visible' => (bool) $contact->portalOverride('portal_visible', false),
            ]);

            $project->attachContact($contact, CaseContactRole::Primary);

            // Everyone else on the inquiry, each their own ProjectContact —
            // so a partner gets their own portal login rather than sharing
            // one identity, and can actually be reached.
            foreach ($data->people as $person) {
                if (! filled($person['name'] ?? null)) {
                    continue;
                }

                $project->attachContact(
                    $this->createContact->resolve($person),
                    CaseContactRole::Partner,
                );
            }

            // A referrer who cannot be found is the same case as one nobody
            // recorded: the detail is optional by design, so a stale or
            // unknown public_id must not fail the whole capture.
            $referrer = $data->referred_by_contact_id === null
                ? null
                : Contact::query()->where('public_id', $data->referred_by_contact_id)->first();

            $capturedAt = $data->captured_at ?? now();

            $lead = Lead::create([
                'case_id' => $project->id,
                'source' => $data->source,
                'source_other' => $data->source_other,
                'stage' => $this->stages->anchored(StagePipeline::Lead, StageAnchor::Entry),
                'stage_entered_at' => $capturedAt,
                'inquiry_text' => $data->inquiry_text,
                'captured_via' => $data->captured_via,
                'captured_via_other' => $data->captured_via_other,
                'captured_by_id' => $actor?->id,
                'captured_at' => $capturedAt,
                'referred_by_contact_id' => $referrer?->id,
            ]);

            // C-25: was dieser Typ über den Namen hinaus verlangt. Durch den
            // einen Schreiber, damit die Erfassung denselben Definitionen
            // gehorcht wie Projektbildschirm und API — „required" bleibt hier
            // ungeprüft, was die Entscheidung jener Action für genau diesen
            // Moment ist.
            if ($data->fields !== []) {
                ($this->writeFields)($project, $data->fields, $actor);
            }

            // Exactly one shoot, and it is the primary one. Mockup 03 collects
            // a single main date; further shoots are added on the project
            // screen, which is what makes is_primary unambiguous here.
            Shoot::create([
                'case_id' => $project->id,
                'kind' => $this->kindFor($data->type),
                'date' => $data->date,
                'call_time' => $data->call_time,
                'end_time' => $data->end_time,
                'venue_name' => $data->venue_name,
                'venue_city' => $data->venue_city,
                'status' => $this->stages->anchored(StagePipeline::Project, StageAnchor::Entry),
                'status_entered_at' => $capturedAt,
                'is_primary' => true,
                'sort_order' => 0,
            ]);

            AuditLogger::record(
                event: 'lead.captured',
                actor: $actor,
                context: ['source' => $data->source?->value, 'via' => $data->captured_via?->value],
                subject: $project->public_id,
                projectId: $lead->case_id,
                occurredAt: $data->captured_at === null ? null : CarbonImmutable::parse($data->captured_at),
            );

            LeadCaptured::dispatch($lead);
            WorkflowEvent::record(WorkflowEventType::InquiryReceived, $project->id);

            return $project;
        });
    }

    /**
     * An address already on file is the same person enquiring again, not a
     * second contact — and C-01's partial unique index on (tenant_id, email)
     * would refuse the insert anyway, with a query exception rather than
     * anything a caller could show a human.
     *
     * The stored name wins over the submitted one. A client who types
     * "L. Meier" into a public form is not renaming the studio's record of
     * Lena Meier, and C-08's form is the first caller that can reach this
     * without a typeahead having already resolved the contact by id.
     */
    private function resolveContact(CaptureInquiryData $data): Contact
    {
        if (filled($data->contact_id)) {
            return Contact::query()->where('public_id', $data->contact_id)->firstOrFail();
        }

        return $this->createContact->resolve([
            'name' => $data->contact_name,
            'email' => $data->contact_email,
            'phone' => $data->contact_phone,
        ]);
    }

    /**
     * AURIC-344: decided here, not taken from the form. The proposal is built
     * from the name as typed, which the stored one can override.
     */
    private function nameOrigin(CaptureInquiryData $data, Contact $contact): CaseNameOrigin
    {
        $type = $this->stages->type($data->type);
        $origin = CaseNameOrigin::of($data->project_name, $contact->name, $type);

        return $origin === CaseNameOrigin::Studio && filled($data->contact_name)
            ? CaseNameOrigin::of($data->project_name, $data->contact_name, $type)
            : $origin;
    }

    private function kindFor(ProjectType|string|null $type): string
    {
        return Shoot::kindFor(is_string($type) ? $this->stages->type($type) : $type);
    }
}
