<?php

namespace App\Automation\Http\Controllers;

use App\Automation\Actions\RunStudioWorkflows;
use App\Automation\Models\Campaign;
use App\Concerns\AuthorizesStaffSettings;
use App\Crm\Support\CrmVocabulary;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** AURIC-151: the campaign dates Vorlage 13 plans for, behind the settings gate like the closures beside them. */
class CampaignController extends Controller
{
    use AuthorizesStaffSettings;

    public function index(CrmVocabulary $vocabulary): Response
    {
        $this->authorizeSettings();

        return Inertia::render('Campaigns/Index', [
            'campaigns' => Campaign::query()->orderBy('date')->get()->map(fn (Campaign $campaign) => [
                'id' => $campaign->public_id,
                'name' => $campaign->name,
                'date' => $campaign->date->format('Y-m-d'),
                'projectType' => $campaign->project_type_key === null ? null : $vocabulary->type($campaign->project_type_key)?->name,
                'activeWithinMonths' => $campaign->active_within_months,
            ])->all(),
            'projectTypes' => $vocabulary->types()->map(fn ($type) => ['key' => $type->key, 'name' => $type->name])->values()->all(),
        ]);
    }

    public function store(Request $request, RunStudioWorkflows $run): RedirectResponse
    {
        $this->authorizeSettings();

        Campaign::create($request->validate([
            'name' => ['required', 'string', 'max:255'],
            'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'project_type_key' => ['nullable', 'string', Rule::exists('project_types', 'key')],
            'active_within_months' => ['nullable', 'integer', 'min:1', 'max:120'],
        ]));
        $run();

        return back();
    }

    public function destroy(Campaign $campaign): RedirectResponse
    {
        $this->authorizeSettings();

        $campaign->delete();

        return back();
    }
}
