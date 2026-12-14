<?php

use App\Automation\Actions\SeedDefaultAutomationRules;
use App\Automation\Models\AutomationRule;
use Illuminate\Database\Migrations\Migration;

/** #750. A studio without seeded rules gets all of them from onboarding. */
return new class extends Migration
{
    public function up(): void
    {
        if (! AutomationRule::query()->whereIn('key', array_column(config('automation.rules'), 'key'))->exists()) {
            return;
        }

        app(SeedDefaultAutomationRules::class)(['inquiry-first-reply']);
    }
};
