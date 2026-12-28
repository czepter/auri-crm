<?php

namespace App\Portal\Http\Controllers;

use App\Crm\Actions\NotifyStudio;
use App\Crm\Data\FormInstanceFieldData;
use App\Crm\Enums\FormFieldType;
use App\Crm\Models\ClientDeepLink;
use App\Crm\Models\Contact;
use App\Crm\Models\FormInstance;
use App\Crm\Models\FormInstanceField;
use App\Crm\Models\FormInstanceFile;
use App\Documents\Actions\RecordDocumentView;
use App\Enums\WorkflowEventType;
use App\Http\Controllers\Controller;
use App\Models\WorkflowEvent;
use App\Portal\Notifications\Studio\QuestionnaireSubmitted;
use App\Portal\Support\LinkedCase;
use App\Support\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * P-03 (#222)'s last open piece. The inquiry screen linked to a
 * questionnaire nobody could fill in: E-02 and E-03 built the whole family
 * admin-only, so the only way a client's answers ever reached the studio was
 * somebody at the studio typing them.
 *
 * The client never edits the questions, only answers them — the reverse of
 * FormInstanceController, which edits the questions and may correct an
 * answer. Both go through FormInstanceField::answer(), which appends a
 * version and touches nothing already written; a client revising their own
 * answer and staff correcting it are the same append, distinguished by who
 * the row names.
 *
 * Reachable only for a questionnaire the studio has actually shared
 * (form_instances.shared_at) on a booking the contact is on. A 404
 * otherwise, in both cases, same rule as everywhere on this surface: a
 * studio's internal checklist lives on the same table and is nobody else's
 * business.
 *
 * A closed questionnaire (form_instances.closed_at) stays readable but takes
 * no further answers or files from the client; staff can still correct it.
 */
class QuestionnaireController extends Controller
{
    private const WITH = ['case', 'fields.currentAnswer', 'fields.files'];

    public function __construct(private readonly NotifyStudio $notifyStudio) {}

    public function show(Request $request, string $case, string $questionnaire, RecordDocumentView $record): Response
    {
        $instance = $this->find($case, $questionnaire);
        $record($request, $instance, 'portal');

        return $this->render($instance, auth('portal')->user(), "/projekte/{$case}/fragebogen/{$questionnaire}");
    }

    public function showShared(Request $request, string $token, RecordDocumentView $record): Response
    {
        $instance = $this->findShared($token);
        $record($request, $instance, 'link');

        return $this->render($instance, null, "/fragebogen/{$token}");
    }

    public function showLinked(Request $request, ClientDeepLink $link, RecordDocumentView $record): Response
    {
        $instance = $this->findLinked($link);
        $record($request, $instance, 'portal');

        return $this->render($instance, auth('portal')->user(), "/link/{$link->public_id}/fragebogen");
    }

    private function render(FormInstance $instance, ?Contact $contact, string $baseUrl): Response
    {
        return Inertia::render('Questionnaire', [
            'contact' => ['name' => $contact?->name ?? ''],
            'baseUrl' => $baseUrl,
            'project' => ['id' => $instance->case->public_id, 'name' => $instance->case->name],
            'questionnaire' => [
                'id' => $instance->public_id,
                'name' => $instance->name,
                'closed' => $instance->isClosed(),
                'revision' => $instance->revision(),
                'fields' => $instance->fields->map(FormInstanceFieldData::fromModel(...))->all(),
            ],
        ]);
    }

    /**
     * One submit for the whole questionnaire, not one request per field: a
     * client answers a form, they do not save eight of them. Only fields
     * whose value actually moved are appended — re-submitting an unchanged
     * questionnaire must not put a second identical version on every row.
     */
    public function update(Request $request, string $case, string $questionnaire): RedirectResponse
    {
        return $this->save($request, $this->find($case, $questionnaire), auth('portal')->user());
    }

    public function updateShared(Request $request, string $token): RedirectResponse
    {
        return $this->save($request, $this->findShared($token), null);
    }

    public function updateLinked(Request $request, ClientDeepLink $link): RedirectResponse
    {
        return $this->save($request, $this->findLinked($link), auth('portal')->user());
    }

    private function save(Request $request, FormInstance $instance, ?Contact $contact): RedirectResponse
    {
        abort_if($instance->isClosed(), 403);

        $validated = $request->validate([
            'revision' => ['nullable', 'string'],
            'answers' => ['array'],
            // 20k rather than 5k because a Gruppenfotos plan travels as JSON
            // through this same map; FormInstanceField::normaliseGroupPhotos()
            // caps what actually survives.
            'answers.*' => ['nullable', 'string', 'max:20000'],
        ]);

        $answers = $validated['answers'] ?? [];
        $revision = $validated['revision'] ?? null;

        $changed = DB::transaction(function () use ($instance, $answers, $revision, $contact) {
            $locked = FormInstance::query()
                ->whereKey($instance->id)
                ->with(self::WITH)
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless($locked->isShared(), 404);
            abort_if($locked->isClosed(), 403);

            $seen = $revision !== null ? $locked->assertQuestionsRevision($revision) : null;

            $answerable = $locked->fields
                ->reject(fn (FormInstanceField $field) => in_array($field->type, [FormFieldType::File, FormFieldType::Section], true))
                ->keyBy('public_id');

            foreach ($answers as $fieldId => $raw) {
                $field = $answerable->get($fieldId);

                if (! $field instanceof FormInstanceField) {
                    if ($this->normalise(is_string($raw) ? $raw : null) !== null) {
                        throw ValidationException::withMessages(['revision' => __('validation.form_questions_changed')]);
                    }

                    continue;
                }

                if ($field->type === FormFieldType::GroupPhotos
                    && ! FormInstanceField::isValidGroupPhotosPayload(is_string($raw) ? $raw : null)) {
                    throw ValidationException::withMessages(['revision' => __('validation.form_questions_changed')]);
                }
            }

            if ($seen !== null) {
                $written = $answerable->filter(fn (FormInstanceField $field) => array_key_exists($field->public_id, $answers))->values();
                $locked->assertAnswersUnchanged($written, $seen);
            }

            $this->assertRequiredAnswered($locked, $answers);

            $changed = 0;

            foreach ($locked->fields as $field) {
                if (in_array($field->type, [FormFieldType::File, FormFieldType::Section], true)
                    || ! array_key_exists($field->public_id, $answers)) {
                    continue;
                }

                $value = $this->valueFor($field, $answers);

                if ($value === $field->currentAnswer?->value) {
                    continue;
                }

                $field->answer($value, $contact);
                $changed++;
            }

            if ($changed > 0) {
                AuditLogger::record(
                    event: 'portal.questionnaire.answered',
                    context: ['contact' => $contact?->public_id, 'fields' => $changed],
                    subject: $locked->public_id,
                    projectId: $locked->case_id,
                );
            }

            // The one submit button is the handing-in; only the first one is the event.
            if ($locked->submitted_at === null) {
                $locked->forceFill(['submitted_at' => now()])->save();

                WorkflowEvent::record(WorkflowEventType::QuestionnaireSubmitted, $locked->case_id, ['questionnaire' => $locked->public_id]);
            }

            return $changed;
        });

        // T-11. On any change, not only on the first submit: the studio is
        // told the answers moved and reads the current ones on the screen.
        if ($changed > 0) {
            ($this->notifyStudio)(new QuestionnaireSubmitted($instance));
        }

        return back();
    }

    /**
     * A file answering a question. Uploaded on its own rather than with the
     * form's one submit — bytes are not something a client retypes when the
     * rest of the page fails validation.
     */
    public function download(string $case, string $questionnaire, string $file): StreamedResponse
    {
        return $this->send($this->find($case, $questionnaire), $file);
    }

    public function downloadShared(string $token, string $file): StreamedResponse
    {
        return $this->send($this->findShared($token), $file);
    }

    public function downloadLinked(ClientDeepLink $link, string $file): StreamedResponse
    {
        return $this->send($this->findLinked($link), $file);
    }

    private function send(FormInstance $instance, string $file): StreamedResponse
    {
        $found = FormInstanceFile::query()
            ->whereIn('form_instance_field_id', $instance->fields->pluck('id'))
            ->where('public_id', $file)
            ->firstOrFail();

        return Storage::disk('documents')->download($found->path, $found->name);
    }

    public function upload(Request $request, string $case, string $questionnaire): RedirectResponse
    {
        return $this->store($request, $this->find($case, $questionnaire), auth('portal')->user());
    }

    public function uploadShared(Request $request, string $token): RedirectResponse
    {
        return $this->store($request, $this->findShared($token), null);
    }

    public function uploadLinked(Request $request, ClientDeepLink $link): RedirectResponse
    {
        return $this->store($request, $this->findLinked($link), auth('portal')->user());
    }

    private function store(Request $request, FormInstance $instance, ?Contact $contact): RedirectResponse
    {
        abort_if($instance->isClosed(), 403);

        $revision = $request->validate(['revision' => ['nullable', 'string']])['revision'] ?? null;

        if ($revision !== null) {
            $instance->assertQuestionsRevision($revision);
        }

        $field = $instance->fields
            ->firstWhere('public_id', $request->input('field'));

        abort_if($field === null || $field->type !== FormFieldType::File, 404);

        $request->validate(['file' => $field->fileRules()]);

        $file = $field->attachFile($request->file('file'), $contact, $revision, requirePortalOpen: true);

        AuditLogger::record(
            event: 'portal.questionnaire.file_uploaded',
            context: ['contact' => $contact?->public_id, 'name' => $file->name],
            subject: $instance->public_id,
            projectId: $instance->case_id,
        );

        ($this->notifyStudio)(new QuestionnaireSubmitted($instance));

        return back();
    }

    /** Scoped through the questionnaire, so a file id from another booking is a 404 and not a delete. */
    public function destroyFile(Request $request, string $case, string $questionnaire, string $file): RedirectResponse
    {
        return $this->remove($request, $this->find($case, $questionnaire), auth('portal')->user(), $file);
    }

    public function destroySharedFile(Request $request, string $token, string $file): RedirectResponse
    {
        return $this->remove($request, $this->findShared($token), null, $file);
    }

    public function destroyLinkedFile(Request $request, ClientDeepLink $link, string $file): RedirectResponse
    {
        return $this->remove($request, $this->findLinked($link), auth('portal')->user(), $file);
    }

    private function remove(Request $request, FormInstance $instance, ?Contact $contact, string $file): RedirectResponse
    {
        abort_if($instance->isClosed(), 403);

        $revision = $request->validate(['revision' => ['nullable', 'string']])['revision'] ?? null;

        [$name, $path] = DB::transaction(function () use ($instance, $file, $revision) {
            $locked = FormInstance::query()->whereKey($instance->id)->with('fields')->lockForUpdate()->firstOrFail();
            abort_unless($locked->isShared(), 404);
            abort_if($locked->isClosed(), 403);

            if ($revision !== null) {
                $locked->assertQuestionsRevision($revision);
            }

            $row = FormInstanceFile::query()
                ->where('public_id', $file)
                ->whereIn('form_instance_field_id', $locked->fields->pluck('id'))
                ->firstOrFail();

            $name = $row->name;
            $path = $row->path;
            $row->delete();

            return [$name, $path];
        });

        Storage::disk('documents')->delete($path);

        AuditLogger::record(
            event: 'portal.questionnaire.file_deleted',
            context: ['contact' => $contact?->public_id, 'name' => $name],
            subject: $instance->public_id,
            projectId: $instance->case_id,
        );

        return back();
    }

    /**
     * What one field's answer is worth once its own type has had a look at
     * it. Both the required check and the write go through here, so a
     * Gruppenfotos plan that normalises to nothing counts as unanswered.
     */
    private function valueFor(FormInstanceField $field, array $answers): ?string
    {
        $raw = $answers[$field->public_id] ?? null;

        return $field->type === FormFieldType::GroupPhotos
            ? FormInstanceField::normaliseGroupPhotos(is_string($raw) ? $raw : null)
            : $this->normalise($raw);
    }

    /**
     * A required question is required of the client too, and the check lives
     * here rather than in the validate() call above because the rules are
     * per row of data this request does not name — the fields come from the
     * questionnaire, never from the payload.
     */
    private function assertRequiredAnswered(FormInstance $instance, array $answers): void
    {
        $missing = $instance->fields
            ->filter(fn (FormInstanceField $field) => $field->required)
            ->filter(fn (FormInstanceField $field) => $field->type === FormFieldType::File
                ? $field->files->isEmpty()
                : (array_key_exists($field->public_id, $answers)
                    ? $this->valueFor($field, $answers) === null
                    : $field->currentAnswer?->value === null))
            ->mapWithKeys(fn (FormInstanceField $field) => [
                "answers.{$field->public_id}" => __('validation.required', ['attribute' => $field->label]),
            ])
            ->all();

        if ($missing !== []) {
            throw ValidationException::withMessages($missing);
        }
    }

    /** An empty box is an unanswered question, not the string "". */
    private function normalise(?string $value): ?string
    {
        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function find(string $case, string $questionnaire): FormInstance
    {
        $found = auth('portal')->user()->visibleProjects()
            ->where('cases.public_id', $case)
            ->firstOrFail();

        return FormInstance::query()
            ->shared()
            ->where('case_id', $found->id)
            ->where('public_id', $questionnaire)
            ->with(self::WITH)
            ->firstOrFail();
    }

    private function findLinked(ClientDeepLink $link): FormInstance
    {
        return LinkedCase::questionnaire($link)->load(self::WITH);
    }

    private function findShared(string $token): FormInstance
    {
        return FormInstance::query()
            ->shared()
            ->where('share_token', $token)
            ->with(self::WITH)
            ->firstOrFail();
    }
}
