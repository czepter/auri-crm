<?php

namespace App\Quotes\Http\Controllers;

use App\Crm\Data\CaseSuggestionData;
use App\Crm\Models\ClientCase;
use App\Documents\Actions\AttachOriginalFile;
use App\Documents\Http\Controllers\LegacyDocumentController;
use App\Enums\Capability;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Payments\Http\Controllers\InvoiceImportController;
use App\Quotes\Actions\DeleteImportedQuote;
use App\Quotes\Actions\ImportQuote;
use App\Quotes\Actions\UpdateImportedQuote;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuoteItem;
use App\Quotes\Support\ImportedQuoteNumberTaken;
use App\Support\AuditLogger;
use App\Tax\Support\TaxCalculator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Quotes a previous system issued, recorded with their original file. Every
 * action checks manageContracts on the project the quote has and on the one
 * an edit moves it to.
 */
class QuoteImportController extends Controller
{
    /** @return array<string, string> The labels of this form, so no message says Belegdatum. */
    public static function attributes(): array
    {
        return ['number' => 'Angebotsnummer', 'sent_on' => 'Angebotsdatum', 'valid_until' => 'Gültig bis', 'accepted_on' => 'Angenommen am', 'case_id' => 'Projekt', 'items.*.title' => 'Titel', 'items.*.unit_price' => 'Preis', 'items.*.quantity' => 'Menge'];
    }

    /** @return array<string, list<mixed>> */
    public static function rules(): array
    {
        $day = ['date_format:Y-m-d'];

        return [
            'number' => ['required', 'string', 'max:64'],
            'case_id' => ['required', 'string'],
            'sent_on' => ['required', ...$day, 'before_or_equal:today'],
            'valid_until' => ['nullable', ...$day, 'after_or_equal:sent_on'],
            'status' => ['required', 'in:sent,accepted,expired,superseded'],
            'accepted_on' => ['nullable', ...$day, 'before_or_equal:today', 'after_or_equal:sent_on', 'prohibited_unless:status,accepted'],
            ...collect(InvoiceImportController::rules())
                ->filter(fn ($rule, string $key) => preg_match('/^(total|vat_rate|items|discount_type|discount_value|tax_lines)(\.|$)/', $key) === 1)
                ->all(),
            'file' => ['nullable', ...LegacyDocumentController::fileRules()],
        ];
    }

    public static function project(array $validated): ClientCase
    {
        return ClientCase::query()->where('public_id', $validated['case_id'])->firstOrFail();
    }

    public static function attachFile(Quote $quote, UploadedFile $file, ?User $actor): Quote
    {
        $quote = app(AttachOriginalFile::class)($quote, $file);

        AuditLogger::record(
            event: 'quote.file_attached',
            actor: $actor,
            context: ['number' => $quote->number],
            subject: $quote->public_id,
            projectId: $quote->case_id,
        );

        return $quote;
    }

    public function create(Request $request): Response
    {
        abort_unless($request->user('staff')->can(Capability::ManageContracts->value), 403);

        $project = $request->query('projekt') === null
            ? null
            : ClientCase::query()->visibleTo($request->user('staff'))->where('public_id', $request->query('projekt'))->first();

        return Inertia::render('Quotes/Import', [
            'quote' => null,
            'project' => $project === null ? null : CaseSuggestionData::fromModel($project),
        ]);
    }

    public function store(Request $request, ImportQuote $import): RedirectResponse
    {
        abort_unless($request->user('staff')->can(Capability::ManageContracts->value), 403);

        $validated = $request->validate([...self::rules(), 'file' => ['required', ...LegacyDocumentController::fileRules()]], [], self::attributes());

        $project = self::project($validated);
        $this->authorize('manageContracts', $project);

        try {
            $quote = $import($validated, $project, $request->file('file'), $request->user('staff'));
        } catch (ImportedQuoteNumberTaken $taken) {
            throw ValidationException::withMessages(['number' => $taken->getMessage()]);
        }

        return redirect("/angebote/{$quote->public_id}");
    }

    public function edit(Quote $quote): Response
    {
        $this->authorizeImport($quote);

        $quote->load(['items', 'case']);

        return Inertia::render('Quotes/Import', [
            'quote' => self::form($quote),
            'project' => CaseSuggestionData::fromModel($quote->case),
        ]);
    }

    public function update(Request $request, Quote $quote, UpdateImportedQuote $update): RedirectResponse
    {
        $this->authorizeImport($quote);

        $validated = $request->validate(self::rules(), [], self::attributes());

        $project = self::project($validated);
        $this->authorize('manageContracts', $project);

        try {
            $update($quote, $validated, $project, $request->file('file'), $request->user('staff'));
        } catch (ImportedQuoteNumberTaken $taken) {
            throw ValidationException::withMessages(['number' => $taken->getMessage()]);
        }

        return redirect("/angebote/{$quote->public_id}");
    }

    public function destroy(Request $request, Quote $quote, DeleteImportedQuote $delete): RedirectResponse
    {
        $this->authorizeImport($quote);

        $number = $quote->number;
        $delete($quote, $request->user('staff'));

        return redirect('/angebote')->with('status', __('quotes.importDeleted', ['number' => $number]));
    }

    public function file(Request $request, Quote $quote): RedirectResponse
    {
        $this->authorizeImport($quote);

        $request->validate(['file' => ['required', ...LegacyDocumentController::fileRules()]]);

        self::attachFile($quote, $request->file('file'), $request->user('staff'));

        return back();
    }

    /** Own quotes have no import routes: they answer as if there were none. */
    private function authorizeImport(Quote $quote): void
    {
        abort_unless($quote->isImported(), 404);
        $this->authorize('manageContracts', $quote->case);
    }

    /**
     * What the form needs to start from an import already stored. The mode
     * is recovered from the rows: one line titled with the number was the
     * quick path.
     *
     * @return array<string, mixed>
     */
    private static function form(Quote $quote): array
    {
        $quick = $quote->items->count() === 1 && $quote->items->first()->title === __('quotes.importQuickTitle', ['number' => $quote->number]) && count($quote->tax_lines) === 1;

        return [
            'id' => $quote->public_id,
            'number' => $quote->number,
            'sentOn' => $quote->sent_at->utc()->format('Y-m-d'),
            'validUntil' => $quote->valid_until?->format('Y-m-d'),
            'status' => $quote->status->value,
            'acceptedOn' => $quote->accepted_at?->utc()->format('Y-m-d'),
            'mode' => $quick ? 'total' : 'items',
            'total' => $quote->gross(),
            'rate' => $quote->tax_lines[0]['rate'],
            'vat' => (int) $quote->vat_amount,
            'vatEdited' => (int) $quote->vat_amount !== app(TaxCalculator::class)->vatFromGross($quote->gross(), (int) $quote->tax_lines[0]['rate']),
            'taxLines' => $quote->tax_lines,
            'discountType' => $quote->discount_type?->value,
            'discountValue' => $quote->discount_value,
            'items' => $quote->items->map(fn (QuoteItem $item) => [
                'title' => $item->title,
                'description' => $item->description,
                'quantity' => (int) $item->quantity,
                'unit_price' => (int) $item->unit_price,
                'discount_type' => $item->discount_type?->value,
                'discount_value' => $item->discount_value,
                'vat_rate' => $item->vat_rate,
            ])->all(),
            'fileName' => $quote->file_name,
        ];
    }
}
