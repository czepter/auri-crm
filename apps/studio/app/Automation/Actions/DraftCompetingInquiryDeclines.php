<?php

namespace App\Automation\Actions;

use App\Automation\Enums\AutomationRunStatus;
use App\Automation\Models\AutomationRun;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Shoot;
use App\Documents\Enums\DocumentTemplateType;
use App\Documents\Models\DocumentTemplate;
use App\Documents\Support\DocumentMergeData;
use App\Documents\Support\MergeFieldResolver;
use App\Documents\Support\PlainTextBody;
use App\Models\StudioSettings;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;

/**
 * AURIC-815: drafts a polite decline mail for every open competing inquiry on
 * the same day as a newly booked case. Never sends automatically and never
 * closes the competing inquiry.
 */
class DraftCompetingInquiryDeclines
{
    public function __construct(private readonly DocumentMergeData $mergeData) {}

    /** @return list<string> */
    public function bookedDatesOf(ClientCase $bookedCase): array
    {
        return $bookedCase->shoots()
            ->uncancelled()
            ->whereNotNull('date')
            ->pluck('date')
            ->map(fn ($date) => $date->format('Y-m-d'))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  list<string>  $bookedDates
     */
    public function collidingDateFor(ClientCase $competitor, array $bookedDates): ?CarbonInterface
    {
        $shoots = $competitor->relationLoaded('shoots')
            ? $competitor->shoots
            : $competitor->shoots()->get();

        return $shoots
            ->reject(fn (Shoot $shoot) => $shoot->isCancelled() || $shoot->date === null)
            ->filter(fn (Shoot $shoot) => in_array($shoot->date->format('Y-m-d'), $bookedDates, true))
            ->sortBy(fn (Shoot $shoot) => [$shoot->is_primary ? 0 : 1, $shoot->date->format('Y-m-d'), $shoot->id])
            ->first()?->date;
    }

    /**
     * @return Collection<int, ClientCase>
     */
    public function competitorsFor(ClientCase $bookedCase): Collection
    {
        $dates = $this->bookedDatesOf($bookedCase);

        if ($dates === []) {
            return collect();
        }

        return ClientCase::query()
            ->whereKeyNot($bookedCase->id)
            ->whereNull('booked_at')
            ->whereNull('closed_at')
            ->whereHas('lead')
            ->whereHas('shoots', fn ($query) => $query->uncancelled()->whereIn('date', $dates))
            ->with(['contacts', 'primaryShoot', 'shoots'])
            ->orderBy('id')
            ->get()
            ->unique('id')
            ->values();
    }

    /**
     * @return array{
     *     created: int,
     *     existing: int,
     *     drafts: list<array{id: string, caseId: string, caseName: string, href: string}>,
     * }
     */
    public function __invoke(ClientCase $bookedCase): array
    {
        $bookedDates = $this->bookedDatesOf($bookedCase);
        $competitors = $this->competitorsFor($bookedCase);

        if ($competitors->isEmpty()) {
            return ['created' => 0, 'existing' => 0, 'drafts' => []];
        }

        $template = DocumentTemplate::query()
            ->current()
            ->ofType(DocumentTemplateType::Mail)
            ->whereRaw('lower(name) = ?', ['termin vergeben'])
            ->orderBy('id')
            ->first();

        $created = 0;
        $existing = 0;
        $drafts = [];

        foreach ($competitors as $competitor) {
            $contact = $this->recipientFor($competitor);

            if ($contact === null) {
                continue;
            }

            $collidingDate = $this->collidingDateFor($competitor, $bookedDates);
            [$subject, $body] = $this->compose($competitor, $contact, $template, $collidingDate);
            $key = hash('sha256', "booking-decline|{$bookedCase->id}|{$competitor->id}");

            try {
                $run = AutomationRun::query()->firstOrCreate(
                    ['idempotency_key' => $key],
                    [
                        'anchorable_type' => $competitor->getMorphClass(),
                        'anchorable_id' => $competitor->id,
                        'fired_at' => now('UTC'),
                        'status' => AutomationRunStatus::AwaitingApproval,
                        'subject' => $subject,
                        'body' => $body,
                        'contact_ids' => [$contact->id],
                    ],
                );
            } catch (UniqueConstraintViolationException) {
                $run = AutomationRun::query()->where('idempotency_key', $key)->firstOrFail();
            }

            if ($run->wasRecentlyCreated) {
                $created++;
            } else {
                $existing++;
            }

            $drafts[] = [
                'id' => $run->public_id,
                'caseId' => $competitor->public_id,
                'caseName' => $competitor->name,
                'href' => "/posteingang/entwuerfe?entwurf={$run->public_id}",
            ];
        }

        return [
            'created' => $created,
            'existing' => $existing,
            'drafts' => $drafts,
        ];
    }

    private function recipientFor(ClientCase $competitor): ?Contact
    {
        $primary = $competitor->primaryContact();

        if ($primary !== null && $primary->dsgvo_erased_at === null && filled($primary->email)) {
            return $primary;
        }

        return $competitor->clientContacts()
            ->whereNull('contacts.dsgvo_erased_at')
            ->whereNotNull('contacts.email')
            ->get()
            ->first(fn (Contact $contact) => filled($contact->email));
    }

    /** @return array{0: string, 1: string} */
    private function compose(ClientCase $competitor, Contact $contact, ?DocumentTemplate $template, ?CarbonInterface $collidingDate): array
    {
        $effectiveDate = $collidingDate ?? $competitor->primaryShoot?->date;

        if ($template !== null) {
            $data = $this->mergeData->forCase($competitor);

            if ($effectiveDate !== null) {
                $data['shoot']['date'] = $effectiveDate->format('d.m.Y');
            }

            $subject = MergeFieldResolver::resolve($template->subject ?? "Wunschtermin für {$competitor->name}", $data);
            $body = PlainTextBody::fromHtml(MergeFieldResolver::resolve($template->body, $data));

            if (filled(trim($subject)) && filled(trim($body))) {
                return [$subject, $body];
            }
        }

        $date = $effectiveDate?->format('d.m.Y');
        $formal = StudioSettings::current()->clientAddress($competitor->addresseeCount()) === 'sie';
        $greeting = $formal ? "Guten Tag {$contact->name}," : "Hallo {$contact->name},";
        $subject = $date !== null
            ? ($formal ? "Ihr Wunschtermin am {$date}" : "Dein Wunschtermin am {$date}")
            : "Wunschtermin für {$competitor->name}";

        $body = $formal
            ? "{$greeting}\n\nvielen Dank für Ihre Anfrage. ".($date !== null ? "Am {$date} sind wir leider bereits vergeben." : 'Der angefragte Termin ist leider bereits vergeben.')."\n\nFalls ein anderer Termin in Frage kommt, melden Sie sich gern. Alles Gute für Ihre Planung."
            : "{$greeting}\n\nvielen Dank für deine Anfrage. ".($date !== null ? "Am {$date} sind wir leider bereits vergeben." : 'Der angefragte Termin ist leider bereits vergeben.')."\n\nFalls ein anderer Termin in Frage kommt, melde dich gern. Alles Gute für deine Planung.";

        return [$subject, $body];
    }
}
