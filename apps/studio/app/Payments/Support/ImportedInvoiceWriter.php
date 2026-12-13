<?php

namespace App\Payments\Support;

use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Payments\Enums\CancellationKind;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Enums\SettledVia;
use App\Payments\Models\Invoice;
use App\Quotes\Support\ImportedTotals;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * Writes the columns, items and installments of an imported invoice. Shared
 * by ImportInvoice and UpdateImportedInvoice, which replace rows instead of
 * updating them: an installment of an issued invoice keeps its amount.
 */
final class ImportedInvoiceWriter
{
    /** The day at noon UTC, so day and year read the same in every timezone. */
    public static function noon(string $day): CarbonImmutable
    {
        return CarbonImmutable::parse($day, 'UTC')->setTime(12, 0);
    }

    /**
     * @param  array<string, mixed>  $data  validated request
     * @param  array{items: list<array<string, mixed>>, lines: list<array{rate: int, net: int, vat: int}>}  $resolved
     */
    public static function fill(Invoice $invoice, array $data, array $resolved, Contact $contact, ?ClientCase $project): void
    {
        $invoice->forceFill([
            'number' => $data['number'],
            'issued_at' => self::noon($data['issued_on']),
            'contact_id' => $contact->id,
            'case_id' => $project?->id,
            'discount_type' => $data['discount_type'] ?? null,
            'discount_value' => $data['discount_value'] ?? null,
            'tax_lines' => $resolved['lines'],
            'cancelled_at' => isset($data['cancelled_on']) ? self::noon($data['cancelled_on']) : null,
            'cancellation_kind' => isset($data['cancelled_on']) ? CancellationKind::Void : null,
            'cancellation_reason' => isset($data['cancelled_on']) ? '' : null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array{items: list<array<string, mixed>>, lines: list<array{rate: int, net: int, vat: int}>}  $resolved
     */
    public static function writeRows(Invoice $invoice, array $data, array $resolved): void
    {
        foreach ($resolved['items'] as $index => $item) {
            $invoice->items()->create([...$item, 'sort_order' => $index]);
        }

        $total = (int) $data['total'];
        $dueOn = $data['due_on'] ?? $data['issued_on'];
        $payments = self::payments($data, $total);
        $remaining = $total - array_sum(array_column($payments, 'amount'));
        $order = 0;

        foreach ($payments as $payment) {
            $invoice->installments()->create([
                'amount' => $payment['amount'],
                'paid_amount' => $payment['amount'],
                'due_on' => $dueOn,
                'status' => PaymentInstallmentStatus::Paid,
                'settled_via' => SettledVia::from($payment['method'] ?? 'transfer'),
                'paid_on' => $payment['paid_on'],
                'payment_reference' => $payment['reference'] ?? null,
                'sort_order' => $order++,
            ]);
        }

        if ($remaining > 0) {
            $invoice->installments()->create([
                'amount' => $remaining,
                'due_on' => $dueOn,
                'status' => isset($data['cancelled_on']) ? PaymentInstallmentStatus::Cancelled : PaymentInstallmentStatus::Invoiced,
                'cancelled_at' => isset($data['cancelled_on']) ? self::noon($data['cancelled_on']) : null,
                'sort_order' => $order,
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<array{amount: int, paid_on: string, method?: ?string, reference?: ?string}>
     */
    private static function payments(array $data, int $total): array
    {
        $payments = isset($data['paid_on'])
            ? [['amount' => $total, 'paid_on' => $data['paid_on']]]
            : array_values($data['payments'] ?? []);

        if (array_sum(array_column($payments, 'amount')) > $total) {
            throw ValidationException::withMessages(['payments' => __('payments.importPaymentsTooHigh', ['amount' => ImportedTotals::euros($total)])]);
        }

        return $payments;
    }
}
