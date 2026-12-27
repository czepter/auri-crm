<?php

namespace App\Crm\Http\Controllers;

use App\Crm\Models\ClientCase;
use App\Crm\Models\InternalNote;
use App\Enums\WorkflowEventType;
use App\Http\Controllers\Controller;
use App\Models\WorkflowEvent;
use App\Support\LiveUpdate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Studio-only, and only ever registered in routes/admin.php. Nothing here may
 * ever be lifted into a portal surface — InternalNoteTest holds that line.
 *
 * No ownership rule on update or delete: the audience is the whole studio, and
 * audit_logs already records who changed what.
 */
class InternalNoteController extends Controller
{
    public function store(Request $request, ClientCase $case): RedirectResponse
    {
        $this->authorize('manageNotes', $case);

        $settled = $request->boolean('settled');

        DB::transaction(function () use ($request, $case, $settled) {
            $note = $case->notes()->create([
                'author_id' => auth('staff')->id(),
                ...$this->validated($request),
            ]);

            if ($settled) {
                WorkflowEvent::record(WorkflowEventType::CaseSettled, $case->id, ['note' => $note->public_id]);
            }
        });

        LiveUpdate::publish();

        return back();
    }

    public function update(Request $request, InternalNote $note): RedirectResponse
    {
        $this->authorize('update', $note);

        $note->update($this->validated($request));

        LiveUpdate::publish();

        return back();
    }

    public function destroy(InternalNote $note): RedirectResponse
    {
        $this->authorize('update', $note);

        $note->delete();

        LiveUpdate::publish();

        return back();
    }

    /**
     * @return array{body: string, occurred_at?: string}
     */
    private function validated(Request $request): array
    {
        return $request->validate([
            'body' => ['required', 'string', 'max:5000'],
            // A call from last week, written up today. Never the future: the
            // thread is a record, not a calendar.
            'occurred_at' => ['nullable', 'date', 'before_or_equal:now'],
        ]);
    }
}
