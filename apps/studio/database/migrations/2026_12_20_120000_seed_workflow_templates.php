<?php

use App\Automation\Actions\SeedWorkflowTemplates;
use App\Models\StudioSettings;
use Illuminate\Database\Migrations\Migration;

/** AURIC-168. A studio still in onboarding gets them on completion, in the register it picks there. */
return new class extends Migration
{
    public function up(): void
    {
        if (StudioSettings::query()->whereNotNull('onboarding_completed_at')->exists()) {
            app(SeedWorkflowTemplates::class)();
        }
    }
};
