<?php

namespace App\Crm\Http\Controllers;

use App\Crm\Actions\OpenLeads;
use App\Crm\Actions\WorkflowColumns;
use App\Crm\Enums\StagePipeline;
use App\Crm\Models\Lead;
use App\Crm\Models\ProjectType as ProjectTypeModel;
use App\Crm\Models\Stage;
use App\Crm\Models\TaskTemplate;
use App\Crm\Support\CrmVocabulary;
use App\Crm\Support\StageSettingsPayload;
use App\Http\Controllers\Controller;
use App\Support\LiveUpdate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * C-07 (#241): two views on the same cases.
 *
 * A board shows where something stands; a table shows what is next. So the
 * table groups by working state rather than by the six funnel stages — the
 * stage is a column in it, not its skeleton.
 *
 * Which view is showing follows one order of precedence: `?ansicht=` wins
 * when it is there (shareable, and the back button stays honest), otherwise
 * the one this user last chose, otherwise the board. The sidebar's own link
 * stays parameterless.
 */
class LeadBoardController extends Controller
{
    public function __invoke(
        Request $request,
        OpenLeads $leads,
        CrmVocabulary $stages,
        StageSettingsPayload $settings,
        WorkflowColumns $workflow,
    ): Response {
        $this->authorize('viewAny', Lead::class);

        $leads->forViewer($request->user('staff'));
        $cards = $leads->cards();

        // Grouped in PHP, in the studio's own stage order. That order is not
        // the alphabetical order of the stored keys, and encoding it in SQL
        // means a case expression kept in sync with the table by hand.
        // The column head carries the count and the sum — the question staff
        // otherwise go to Auswertungen for.
        $columns = $stages->ordered(StagePipeline::Lead)
            ->filter(fn (Stage $stage) => $stage->is_active)
            ->map(function (Stage $stage) use ($cards) {
                $inStage = $cards->where('stage', $stage->key)->values();

                return [
                    'stage' => $stage->key,
                    'label' => $stage->name,
                    'color' => $stage->color->css(),
                    'cards' => $inStage->all(),
                    'total' => (int) $inStage->sum('value'),
                ];
            })->values()->all();

        $tab = $this->tab($request);

        return Inertia::render('Leads/Board', [
            'columns' => LiveUpdate::live($columns),
            'groups' => LiveUpdate::live($leads->groups()),
            'queue' => LiveUpdate::live($leads->queue()),
            'tab' => $tab,
            'tabCounts' => LiveUpdate::live($leads->tabCounts()),
            'waitingForReplyCount' => LiveUpdate::live($leads->waitingForReplyCount()),
            'rows' => LiveUpdate::live($leads->forTab($tab)),
            'view' => $this->view($request),
            'stageSettings' => LiveUpdate::live($settings()),
            'settingsSelection' => $settings->selection($request),
            'returnTo' => $settings->returnTo($request),
            // Only fetched when the panel opens (a partial reload asking for
            // it), and only for whoever may edit the templates at all.
            'workflow' => Inertia::optional(
                fn () => $request->user('staff')->can('viewAny', TaskTemplate::class)
                    ? $workflow($this->workflowType($request, $stages), StagePipeline::Lead)
                    : null,
            ),
        ]);
    }

    /** The type the panel is showing, or the studio's first one. */
    private function workflowType(Request $request, CrmVocabulary $stages): ProjectTypeModel
    {
        return $stages->type((string) $request->query('workflow_typ'))
            ?? $stages->types()->first();
    }

    /**
     * The chosen view, kept on the user so it survives a second machine and a
     * reinstall. A cookie would not, and the whole point of the setting is
     * that nobody has to make it twice.
     */
    public function chooseView(Request $request): RedirectResponse
    {
        $validated = $request->validate(['ansicht' => ['required', 'in:board,liste']]);

        auth('staff')->user()->update(['lead_view' => $validated['ansicht']]);

        return back();
    }

    private function view(Request $request): string
    {
        $asked = $request->query('ansicht');

        if (in_array($asked, ['board', 'liste'], true)) {
            return $asked;
        }

        if ($request->query('stand') !== null) {
            return 'liste';
        }

        return auth('staff')->user()->lead_view ?? 'liste';
    }

    private function tab(Request $request): string
    {
        $asked = $request->query('stand');

        return in_array($asked, OpenLeads::TABS, true) ? $asked : 'du_bist_dran';
    }
}
