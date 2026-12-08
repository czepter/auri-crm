<?php

namespace App\Contracts\Support;

use App\Contracts\Models\Contract;
use App\Documents\Data\TimelineEntryData;
use Illuminate\Support\Collection;

class ContractTimeline
{
    /**
     * @param  Collection<int, Contract>  $versions  newest Fassung first, signers and their contacts loaded
     * @return list<TimelineEntryData>
     */
    public function __invoke(Collection $versions): array
    {
        $entries = [];

        foreach ($versions as $version) {
            $entries[] = TimelineEntryData::at('version', $version->sent_at ?? $version->rendered_at, $version->state->label(), count: $version->version, id: $version->public_id);
        }

        foreach ($versions->first()?->signers ?? [] as $signer) {
            if ($signer->signed_at !== null) {
                $entries[] = TimelineEntryData::at('signed', $signer->signed_at, $signer->contact->name);
            }

            if ($signer->reminded_at !== null) {
                $entries[] = TimelineEntryData::at('reminded', $signer->reminded_at, $signer->contact->name);
            }
        }

        return TimelineEntryData::newestFirst($entries);
    }
}
