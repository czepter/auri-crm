<?php

use App\Automation\Actions\SeedDefaultAutomationRules;
use App\Automation\Enums\AutomationCondition;
use App\Automation\Models\AutomationRule;
use Illuminate\Database\Migrations\Migration;

/** #749. A studio without seeded rules gets all of them from onboarding. */
return new class extends Migration
{
    public function up(): void
    {
        if (! AutomationRule::query()->whereIn('key', array_column(config('automation.rules'), 'key'))->exists()) {
            return;
        }

        AutomationRule::query()->where('key', 'quote-no-reply')->whereNull('condition')
            ->update(['condition' => AutomationCondition::QuoteUnanswered]);

        app(SeedDefaultAutomationRules::class)(['quote-no-reply-second', 'quote-no-reply-third']);
    }
};
