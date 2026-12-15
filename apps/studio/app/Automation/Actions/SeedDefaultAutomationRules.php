<?php

namespace App\Automation\Actions;

use App\Automation\Enums\AutomationRecipient;
use App\Automation\Models\AutomationRule;
use App\Models\StudioSettings;

/**
 * E-09: loads config/automation.php's default rule set for the current
 * tenant. Matched on 'key', so a tenant's edit to a seeded rule survives a
 * second pass — firstOrCreate only inserts a key it has not seen.
 *
 * @param  ?list<string>  $keys  only these entries
 * @return int how many were created
 */
class SeedDefaultAutomationRules
{
    public function __invoke(?array $keys = null): int
    {
        $created = 0;

        foreach (config('automation.rules') as $entry) {
            if ($keys !== null && ! in_array($entry['key'], $keys, true)) {
                continue;
            }

            // #439: a client-facing text is keyed formal/informal; the studio's register picks one.
            $entry = array_map(fn ($value) => is_array($value) ? $value[StudioSettings::current()->client_register] : $value, $entry);

            // A client rule waits for its preview; the studio's own run from the start.
            $entry += ['is_active' => ($entry['recipient_type'] ?? AutomationRecipient::Client) !== AutomationRecipient::Client];

            if (AutomationRule::query()->firstOrCreate(['key' => $entry['key']], $entry)->wasRecentlyCreated) {
                $created++;
            }
        }

        return $created;
    }
}
