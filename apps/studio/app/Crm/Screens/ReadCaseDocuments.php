<?php

namespace App\Crm\Screens;

use App\Contracts\Enums\ContractState;
use App\Crm\Data\CaseDocumentData;
use App\Crm\Enums\FormFieldType;
use App\Crm\Models\ClientCase;
use App\Crm\Models\FormInstance;
use App\Crm\Models\FormInstanceField;
use App\Models\User;
use App\Quotes\Enums\QuoteStatus;
use Illuminate\Support\Collection;

class ReadCaseDocuments
{
    /** @return list<CaseDocumentData> */
    public function __invoke(ClientCase $case, User $viewer): array
    {
        $items = [];

        foreach ($case->quotes()->own()->where('status', '!=', QuoteStatus::Superseded)->with('views')->orderByDesc('id')->get() as $quote) {
            [$viewedAt, $lastViewedAt, $viewCount] = $this->viewStats($quote->views);
            $items[] = new CaseDocumentData(
                id: $quote->public_id,
                kind: 'quote',
                title: $quote->number ?? 'Angebot',
                status: $quote->status->value,
                viewedAt: $viewedAt,
                lastViewedAt: $lastViewedAt,
                viewCount: $viewCount,
                href: "/angebote/{$quote->public_id}",
            );
        }

        foreach ($case->contracts()->where('state', '!=', ContractState::Superseded)->with(['template', 'signature', 'views'])->orderByDesc('version')->get() as $contract) {
            [$viewedAt, $lastViewedAt, $viewCount] = $this->viewStats($contract->views);
            $items[] = new CaseDocumentData(
                id: $contract->public_id,
                kind: 'contract',
                title: $contract->template->name,
                status: $contract->signature !== null ? 'signed' : $contract->state->value,
                viewedAt: $viewedAt,
                lastViewedAt: $lastViewedAt,
                viewCount: $viewCount,
                href: "/auftraege/{$case->public_id}/vertrag",
            );
        }

        foreach ($case->formInstances()->with(['fields.currentAnswer', 'fields.files', 'views'])->orderBy('id')->get() as $instance) {
            [$viewedAt, $lastViewedAt, $viewCount] = $this->viewStats($instance->views);
            [$answered, $total] = $this->questionCounts($instance);
            $items[] = new CaseDocumentData(
                id: $instance->public_id,
                kind: 'questionnaire',
                title: $instance->name,
                status: match (true) {
                    $instance->isClosed() => 'closed',
                    $instance->submitted_at !== null => 'submitted',
                    $instance->isShared() => 'shared',
                    default => 'draft',
                },
                viewedAt: $viewedAt,
                lastViewedAt: $lastViewedAt,
                viewCount: $viewCount,
                href: "/auftraege/{$case->public_id}/frageboegen",
                answeredCount: $answered,
                questionCount: $total,
            );
        }

        if ($viewer->can('managePaymentPlan', $case)) {
            foreach ($case->invoices()->with(['installments', 'views'])->orderBy('id')->get() as $invoice) {
                [$viewedAt, $lastViewedAt, $viewCount] = $this->viewStats($invoice->views);
                $items[] = new CaseDocumentData(
                    id: $invoice->public_id,
                    kind: 'invoice',
                    title: $invoice->number,
                    status: $invoice->status(),
                    viewedAt: $viewedAt,
                    lastViewedAt: $lastViewedAt,
                    viewCount: $viewCount,
                    href: "/rechnungen/{$invoice->public_id}",
                );
            }
        }

        return $items;
    }

    /** @return array{0: ?string, 1: ?string, 2: int} */
    private function viewStats(Collection $views): array
    {
        $counting = $views->where('counts', true);

        return [
            $counting->min('viewed_at')?->toIso8601String(),
            $counting->max('viewed_at')?->toIso8601String(),
            $counting->count(),
        ];
    }

    /** @return array{0: int, 1: int} */
    private function questionCounts(FormInstance $instance): array
    {
        $questions = $instance->fields->reject(fn (FormInstanceField $field) => $field->type === FormFieldType::Section);
        $answered = $questions->filter(fn (FormInstanceField $field) => $field->type === FormFieldType::File
            ? $field->files->isNotEmpty()
            : $field->currentAnswer?->value !== null)->count();

        return [$answered, $questions->count()];
    }
}
