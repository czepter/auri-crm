<?php

namespace App\Integration\Mcp\Tools;

use App\Integration\Mcp\ToolDefinition;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/**
 * The invoice as a document of its own, its drafts, and Gutschriften —
 * `scope:manage_contracts` on the api surface. issue_invoice (MoneyTools)
 * bills one installment; the tools here write positions.
 */
final class InvoiceTools
{
    /** @return list<ToolDefinition> */
    public static function definitions(): array
    {
        return [
            new ToolDefinition(
                name: 'list_invoices',
                title: 'List invoices',
                description: 'Issued invoices with status, amounts, paid and credited sums and their Gutschriften, oldest id first. imported marks invoices from a previous system. Drafts are not listed here: list_invoice_drafts.',
                method: 'GET',
                path: '/invoices',
                schema: fn (JsonSchema $schema) => [
                    'cursor' => $schema->string()->description('Opaque cursor from a previous call\'s nextCursor.'),
                ],
                annotations: ToolDefinition::READ,
                structure: fn (array $body) => ['invoices' => $body['data'], 'nextCursor' => $body['meta']['next_cursor']],
            ),

            new ToolDefinition(
                name: 'get_invoice',
                title: 'Get an invoice',
                description: 'One invoice with its positions, net, VAT, gross and what happened to it. portalUrl is the client\'s link to it, null while its project is hidden in the portal.',
                method: 'GET',
                path: '/invoices/{invoice}',
                schema: fn (JsonSchema $schema) => [
                    'invoice' => $schema->string()->description('The invoice public id')->required(),
                ],
                annotations: ToolDefinition::READ,
                structure: fn (array $body) => ['invoice' => $body['data']],
            ),

            new ToolDefinition(
                name: 'issue_invoice_from_items',
                title: 'Issue an invoice from positions',
                description: 'Draw an invoice number and issue an invoice written from positions rather than from one installment (issue_invoice). Name a contact or a case; with a case alone the primary contact is the recipient. A position naming an `installment_id` bills that rate at its own gross, every other position is charged on top and needs due_on. Amounts are in cents. Immutable once issued. For an invoice that already exists on paper use import_invoice. Refused while the studio has neither Steuernummer nor USt-IdNr. on file, and for an issued_on before the latest invoice.',
                method: 'POST',
                path: '/invoices',
                schema: fn (JsonSchema $schema) => self::invoiceFields($schema, issue: true),
                annotations: ToolDefinition::OVERWRITES,
                silent: false,
                structure: fn (array $body) => ['invoice' => $body['data'], 'warnings' => $body['warnings'] ?? []],
            ),

            new ToolDefinition(
                name: 'import_invoice',
                title: 'Import an invoice',
                description: 'Record an invoice the previous system issued, keeping its own number, date and total. It draws no number, is never sent, never reaches the portal, and counts in the reports by its issue date. total is the gross in cents and always wins; give vat_rate for one rate, or items (net unit_price, may be negative) or tax_lines for several. Money received is paid_on (all of it) or payments (each with amount and paid_on); what is left stays open with due_on. cancelled_on marks a cancelled invoice. A repeated number with the same figures returns the existing invoice (created false); other figures are refused with 409. Returns upload.url when no file came along: POST the file there as multipart form field "file" (PDF, JPG or PNG, at most 10 MB) without a bearer token. The URL works once and for 15 minutes; create_invoice_upload_link issues a new one.',
                method: 'POST',
                path: '/invoices/import',
                schema: fn (JsonSchema $schema) => self::importFields($schema),
                annotations: ToolDefinition::ADDS,
                silent: false,
                structure: fn (array $body) => ['invoice' => $body['data'], 'created' => $body['created'], 'upload' => $body['upload']],
            ),

            new ToolDefinition(
                name: 'update_imported_invoice',
                title: 'Update an imported invoice',
                description: 'Replace an imported invoice with the figures given; payments are rewritten from paid_on or payments. A cancellation stays unless cancelled_on is given; null lifts it. Own invoices are refused.',
                method: 'PUT',
                path: '/invoices/{invoice}/import',
                schema: fn (JsonSchema $schema) => [
                    'invoice' => $schema->string()->description('The invoice public id')->required(),
                    ...self::importFields($schema),
                ],
                annotations: ToolDefinition::OVERWRITES,
                silent: false,
                structure: fn (array $body) => ['invoice' => $body['data'], 'upload' => $body['upload']],
            ),

            new ToolDefinition(
                name: 'delete_imported_invoice',
                title: 'Delete an imported invoice',
                description: 'Delete an imported invoice with its file and payments. There is no undo. Own invoices are refused.',
                method: 'DELETE',
                path: '/invoices/{invoice}/import',
                schema: fn (JsonSchema $schema) => [
                    'invoice' => $schema->string()->description('The invoice public id')->required(),
                ],
                annotations: ToolDefinition::OVERWRITES,
                silent: false,
                confirmation: fn (array $arguments) => 'Deleted imported invoice '.$arguments['invoice'].'.',
            ),

            new ToolDefinition(
                name: 'create_invoice_upload_link',
                title: 'Create an upload link for an imported invoice',
                description: 'A new upload URL for an imported invoice that has no file yet.',
                method: 'POST',
                path: '/invoices/{invoice}/upload-link',
                schema: fn (JsonSchema $schema) => [
                    'invoice' => $schema->string()->description('The invoice public id')->required(),
                ],
                annotations: ToolDefinition::ADDS,
                structure: fn (array $body) => ['upload' => $body['upload']],
            ),

            new ToolDefinition(
                name: 'list_invoice_drafts',
                title: 'List invoice drafts',
                description: 'Invoices saved without a number. The id is what get_invoice_draft, update_invoice_draft, delete_invoice_draft and issue_invoice_draft take.',
                method: 'GET',
                path: '/invoice-drafts',
                schema: fn (JsonSchema $schema) => [
                    'cursor' => $schema->string()->description('Opaque cursor from a previous call\'s nextCursor.'),
                ],
                annotations: ToolDefinition::READ,
                structure: fn (array $body) => ['drafts' => $body['data'], 'nextCursor' => $body['meta']['next_cursor']],
            ),

            new ToolDefinition(
                name: 'get_invoice_draft',
                title: 'Get an invoice draft',
                description: 'One invoice draft with the form as it was saved.',
                method: 'GET',
                path: '/invoice-drafts/{draft}',
                schema: fn (JsonSchema $schema) => [
                    'draft' => $schema->string()->description('The invoice draft public id')->required(),
                ],
                annotations: ToolDefinition::READ,
                structure: fn (array $body) => ['draft' => $body['data']],
            ),

            new ToolDefinition(
                name: 'create_invoice_draft',
                title: 'Create an invoice draft',
                description: 'Save invoice positions without drawing a number. Every field is optional: a half-filled form is a valid draft. issue_invoice_draft issues it.',
                method: 'POST',
                path: '/invoice-drafts',
                schema: fn (JsonSchema $schema) => self::invoiceFields($schema, issue: false),
                silent: false,
                structure: fn (array $body) => ['draft' => $body['data']],
            ),

            new ToolDefinition(
                name: 'update_invoice_draft',
                title: 'Update an invoice draft',
                description: 'Replace an invoice draft with the form given. Fields left out are cleared, not kept.',
                method: 'PUT',
                path: '/invoice-drafts/{draft}',
                schema: fn (JsonSchema $schema) => [
                    'draft' => $schema->string()->description('The invoice draft public id')->required(),
                    ...self::invoiceFields($schema, issue: false),
                ],
                annotations: ToolDefinition::OVERWRITES,
                silent: false,
                structure: fn (array $body) => ['draft' => $body['data']],
            ),

            new ToolDefinition(
                name: 'delete_invoice_draft',
                title: 'Delete an invoice draft',
                description: 'Delete an invoice draft. There is no undo.',
                method: 'DELETE',
                path: '/invoice-drafts/{draft}',
                schema: fn (JsonSchema $schema) => [
                    'draft' => $schema->string()->description('The invoice draft public id')->required(),
                ],
                annotations: ToolDefinition::OVERWRITES,
                silent: false,
                confirmation: fn (array $arguments) => 'Deleted invoice draft '.$arguments['draft'].'.',
            ),

            new ToolDefinition(
                name: 'issue_invoice_draft',
                title: 'Issue an invoice draft',
                description: 'Issue a saved draft as it stands, with the same rules as issue_invoice_from_items. The draft is deleted once the invoice exists.',
                method: 'POST',
                path: '/invoice-drafts/{draft}/issue',
                schema: fn (JsonSchema $schema) => [
                    'draft' => $schema->string()->description('The invoice draft public id')->required(),
                ],
                annotations: ToolDefinition::OVERWRITES,
                silent: false,
                structure: fn (array $body) => ['invoice' => $body['data'], 'warnings' => $body['warnings'] ?? []],
            ),

            new ToolDefinition(
                name: 'list_credit_notes',
                title: 'List credit notes',
                description: 'Issued Gutschriften with the invoice each one credits, oldest id first. imported marks Gutschriften from a previous system.',
                method: 'GET',
                path: '/credit-notes',
                schema: fn (JsonSchema $schema) => [
                    'cursor' => $schema->string()->description('Opaque cursor from a previous call\'s nextCursor.'),
                ],
                annotations: ToolDefinition::READ,
                structure: fn (array $body) => ['creditNotes' => $body['data'], 'nextCursor' => $body['meta']['next_cursor']],
            ),

            new ToolDefinition(
                name: 'issue_credit_note',
                title: 'Issue a credit note',
                description: 'Draw a Gutschrift number against a paid invoice. On single-VAT invoices, pass `positions` (1-based `items[*].position` from get_invoice) to credit specific positions; on active mixed-VAT invoices only the full open remainder without `positions` is allowed. On cancelled orders, partial refunds are split cent-exact pro-rata across VAT rates, and for an open partially-paid plan rate `refund_amount` (0..paid) MUST be passed explicitly (the unpaid remainder is cancelled automatically alongside it). `amount` is in cents (derived from `positions` or `refund_amount` when omitted, validated for equality when given); a Stripe payment is refunded up to `refund_amount`. issued_on may not lie before the invoice or the latest Gutschrift. With `send` the invoice\'s contact is mailed the Gutschrift. Immutable once issued. For a Gutschrift that already exists on paper use import_credit_note. Identical repeats never refund a second time; pass a distinct `request_token` to issue another Gutschrift with the same amount and reason.',
                method: 'POST',
                path: '/invoices/{invoice}/credit-notes',
                schema: fn (JsonSchema $schema) => [
                    'invoice' => $schema->string()->description('The invoice public id')->required(),
                    'positions' => $schema->array()->items($schema->integer()->min(1))->min(1)->description('1-based invoice position numbers (from get_invoice items[*].position) to credit on single-VAT invoices. Refused with 422 on mixed-VAT invoices.'),
                    'amount' => $schema->integer()->min(1)->nullable()->description('Cents. Required unless positions or refund_amount is given.'),
                    'refund_amount' => $schema->integer()->min(0)->nullable()->description('Cents to refund to the client. Required when crediting an open partially-paid plan rate on a cancelled order.'),
                    'reason' => $schema->string()->max(1000)->required(),
                    'issued_on' => $schema->string()->nullable()->description('YYYY-MM-DD, never in the future. Defaults to today.'),
                    'intro' => $schema->string()->nullable(),
                    'outro' => $schema->string()->nullable(),
                    'send' => $schema->boolean()->description('Mail the Gutschrift to the invoice\'s contact.'),
                    'without_stripe_refund' => $schema->boolean()->description('Record the Gutschrift without issuing a Stripe refund (for charges already refunded directly in Stripe).'),
                    'request_token' => $schema->string()->max(128)->nullable()->description('Optional token to trigger a deliberately separate Gutschrift with identical amount and reason.'),
                ],
                annotations: ToolDefinition::OVERWRITES,
                silent: false,
                payload: fn (array $args) => array_diff_key($args, ['invoice' => true, 'request_token' => true]),
                structure: fn (array $body, bool $replayed = false) => array_filter([
                    'creditNote' => $body['data'],
                    'created' => ! $replayed,
                    'notice' => $replayed
                        ? 'Wiederholung einer bestehenden Gutschrift: nichts Neues erstattet. Für eine zweite Gutschrift mit gleichem Betrag und Grund ein eigenes request_token übergeben.'
                        : null,
                ], fn (mixed $value) => $value !== null),
            ),

            new ToolDefinition(
                name: 'import_credit_note',
                title: 'Import a credit note',
                description: 'Record a Gutschrift the previous system issued against an imported invoice, keeping its own number, date and amount (gross, cents). It draws no number, refunds nothing, is never sent, never reaches the portal, and lowers revenue on its date. The invoice must come from import_invoice and not be cancelled; all Gutschriften of the invoice together may not exceed its total. reason is optional. A repeated number with the same invoice, date and amount returns the existing Gutschrift (created false); other figures are refused with 409. Returns upload.url when no file came along: POST the file there as multipart form field "file" (PDF, JPG or PNG, at most 10 MB) without a bearer token. The URL works once and for 15 minutes; create_credit_note_upload_link issues a new one.',
                method: 'POST',
                path: '/invoices/{invoice}/credit-notes/import',
                schema: fn (JsonSchema $schema) => [
                    'invoice' => $schema->string()->description('The invoice public id')->required(),
                    ...self::creditNoteImportFields($schema),
                ],
                annotations: ToolDefinition::ADDS,
                silent: false,
                structure: fn (array $body) => ['creditNote' => $body['data'], 'created' => $body['created'], 'upload' => $body['upload']],
            ),

            new ToolDefinition(
                name: 'update_imported_credit_note',
                title: 'Update an imported credit note',
                description: 'Replace number, date, amount and reason of an imported Gutschrift. Own Gutschriften are refused.',
                method: 'PUT',
                path: '/credit-notes/{creditNote}/import',
                schema: fn (JsonSchema $schema) => [
                    'creditNote' => $schema->string()->description('The credit note public id')->required(),
                    ...self::creditNoteImportFields($schema),
                ],
                annotations: ToolDefinition::OVERWRITES,
                silent: false,
                structure: fn (array $body) => ['creditNote' => $body['data'], 'upload' => $body['upload']],
            ),

            new ToolDefinition(
                name: 'delete_imported_credit_note',
                title: 'Delete an imported credit note',
                description: 'Delete an imported Gutschrift with its file. There is no undo. Own Gutschriften are refused.',
                method: 'DELETE',
                path: '/credit-notes/{creditNote}/import',
                schema: fn (JsonSchema $schema) => [
                    'creditNote' => $schema->string()->description('The credit note public id')->required(),
                ],
                annotations: ToolDefinition::OVERWRITES,
                silent: false,
                confirmation: fn (array $arguments) => 'Deleted imported credit note '.$arguments['creditNote'].'.',
            ),

            new ToolDefinition(
                name: 'create_credit_note_upload_link',
                title: 'Create an upload link for an imported credit note',
                description: 'A new upload URL for an imported Gutschrift that has no file yet.',
                method: 'POST',
                path: '/credit-notes/{creditNote}/upload-link',
                schema: fn (JsonSchema $schema) => [
                    'creditNote' => $schema->string()->description('The credit note public id')->required(),
                ],
                annotations: ToolDefinition::ADDS,
                structure: fn (array $body) => ['upload' => $body['upload']],
            ),

            new ToolDefinition(
                name: 'get_credit_note_draft',
                title: 'Get a credit note draft',
                description: 'The Gutschrift form saved for an invoice, null if none.',
                method: 'GET',
                path: '/invoices/{invoice}/credit-note-draft',
                schema: fn (JsonSchema $schema) => [
                    'invoice' => $schema->string()->description('The invoice public id')->required(),
                ],
                annotations: ToolDefinition::READ,
                structure: fn (array $body) => ['draft' => $body['data']],
            ),

            new ToolDefinition(
                name: 'save_credit_note_draft',
                title: 'Save a credit note draft',
                description: 'Keep a Gutschrift form for an invoice without drawing a number. One draft per invoice: saving again replaces it. Issuing a Gutschrift for the invoice deletes it.',
                method: 'PUT',
                path: '/invoices/{invoice}/credit-note-draft',
                schema: fn (JsonSchema $schema) => [
                    'invoice' => $schema->string()->description('The invoice public id')->required(),
                    'issued_on' => $schema->string()->nullable()->description('YYYY-MM-DD'),
                    'intro' => $schema->string()->nullable(),
                    'outro' => $schema->string()->nullable(),
                    'reason' => $schema->string()->max(1000)->nullable(),
                    'send' => $schema->boolean(),
                    'taken' => $schema->array()->items($schema->boolean())->description('Per invoice position, in order: whether the Gutschrift takes it back.'),
                    'positions' => $schema->array()->items($schema->integer()->min(1))->description('1-based invoice position numbers to credit.'),
                    'credit_full_remainder' => $schema->boolean()->description('Save draft for crediting the complete open remainder without individual positions.'),
                    'credit_free_only' => $schema->boolean()->description('Save draft for crediting only unpaid free positions without refund on a cancelled order.'),
                    'refund_amount' => $schema->integer()->min(0)->nullable()->description('Cents to refund to the client (optional, for cancelled-order drafts).'),
                ],
                annotations: ToolDefinition::OVERWRITES,
                silent: false,
                structure: fn (array $body) => ['draft' => $body['data']],
            ),

            new ToolDefinition(
                name: 'delete_credit_note_draft',
                title: 'Delete a credit note draft',
                description: 'Delete the Gutschrift draft of an invoice. There is no undo.',
                method: 'DELETE',
                path: '/invoices/{invoice}/credit-note-draft',
                schema: fn (JsonSchema $schema) => [
                    'invoice' => $schema->string()->description('The invoice public id')->required(),
                ],
                annotations: ToolDefinition::OVERWRITES,
                silent: false,
                confirmation: fn (array $arguments) => 'Deleted the credit note draft of invoice '.$arguments['invoice'].'.',
            ),
        ];
    }

    /** @return array<string, mixed> */
    private static function invoiceFields(JsonSchema $schema, bool $issue): array
    {
        $required = fn ($type) => $issue ? $type->required() : $type;

        return [
            'contact_id' => $schema->string()->nullable()->description('Recipient contact public id.'),
            'case_id' => $schema->string()->nullable()->description('Project public id; its primary contact is the recipient when no contact is named.'),
            'issued_on' => $schema->string()->nullable()->description('YYYY-MM-DD, never in the future. Defaults to today.'),
            'service_on' => $schema->string()->nullable()->description('Date of service, YYYY-MM-DD. Defaults to the gallery handover, else the shoot; required when the project has neither. VAT rate and status follow it.'),
            'due_on' => $schema->string()->nullable()->description('YYYY-MM-DD, not before issued_on. Required when a position is not an installment. For an installment dated before issued_on it is the payment date and defaults to issued_on plus the studio\'s payment term.'),
            'intro' => $schema->string()->nullable(),
            'outro' => $schema->string()->nullable(),
            'discount_type' => $schema->string()->enum(['percentage', 'amount'])->nullable(),
            'discount_value' => $schema->integer()->min(1)->nullable()->description('Percent, or cents for type amount.'),
            'items' => $required($schema->array()->items($schema->object([
                'title' => $issue ? $schema->string()->max(255)->required() : $schema->string()->max(255)->nullable(),
                'description' => $schema->string()->max(2000)->nullable(),
                'quantity' => $schema->integer()->min(1)->nullable(),
                'unit_price' => $schema->integer()->min(0)->nullable()->description('Net cents'),
                'discount_type' => $schema->string()->enum(['percentage', 'amount'])->nullable(),
                'discount_value' => $schema->integer()->min(1)->nullable(),
                'tax_category' => $schema->string()->enum(['standard', 'reduced', 'zero'])->description('VAT category; the percentage follows from the date. Defaults to standard. Not allowed beside installment_id.'),
                'installment_id' => $schema->string()->nullable()->description('Payment installment public id to bill at its own gross.'),
                'quote_item_id' => $schema->string()->nullable()->description('Quote item public id of the project\'s accepted quote this position bills.'),
                'time_quote_id' => $schema->string()->nullable()->description('Public id of the project\'s accepted hourly quote whose time this position bills; at most one of installment_id, quote_item_id, time_quote_id.'),
            ]))->min($issue ? 1 : 0)),
        ];
    }

    /** @return array<string, mixed> */
    private static function creditNoteImportFields(JsonSchema $schema): array
    {
        return [
            'number' => $schema->string()->max(64)->description('The number the previous system gave it')->required(),
            'issued_on' => $schema->string()->description('YYYY-MM-DD, never in the future, not before the invoice')->required(),
            'amount' => $schema->integer()->min(1)->description('Gross, in cents')->required(),
            'reason' => $schema->string()->max(1000)->nullable(),
        ];
    }

    /** @return array<string, mixed> */
    public static function importFields(JsonSchema $schema): array
    {
        $discount = fn () => $schema->string()->enum(['percentage', 'amount'])->nullable();

        return [
            'number' => $schema->string()->max(64)->description('The number the previous system gave it')->required(),
            'issued_on' => $schema->string()->description('YYYY-MM-DD, never in the future')->required(),
            'due_on' => $schema->string()->nullable()->description('YYYY-MM-DD'),
            'contact_id' => $schema->string()->nullable()->description('Recipient contact public id.'),
            'case_id' => $schema->string()->nullable()->description('Project public id; its primary contact is the recipient when no contact is named.'),
            'total' => $schema->integer()->min(1)->description('Gross, in cents')->required(),
            'vat_rate' => $schema->integer()->min(0)->max(10000)->nullable()->description('Hundredths of a percent: 1900 is 19 %. Required without items.'),
            'items' => $schema->array()->items($schema->object([
                'title' => $schema->string()->max(255)->required(),
                'description' => $schema->string()->max(2000)->nullable(),
                'quantity' => $schema->integer()->min(1)->required(),
                'unit_price' => $schema->integer()->min(-2147483647)->required()->description('Net cents, negative for a deduction'),
                'vat_rate' => $schema->integer()->min(0)->max(10000)->nullable(),
                'discount_type' => $discount(),
                'discount_value' => $schema->integer()->min(1)->nullable(),
            ]))->nullable(),
            'discount_type' => $discount(),
            'discount_value' => $schema->integer()->min(1)->nullable()->description('Percent, or cents for type amount.'),
            'tax_lines' => $schema->array()->items($schema->object([
                'rate' => $schema->integer()->min(0)->max(10000)->required(),
                'net' => $schema->integer()->required(),
                'vat' => $schema->integer()->required(),
            ]))->nullable()->description('Net and VAT per rate in cents, as printed on the invoice.'),
            'paid_on' => $schema->string()->nullable()->description('YYYY-MM-DD: paid in full on this day. Not together with payments.'),
            'payments' => $schema->array()->items($schema->object([
                'amount' => $schema->integer()->min(1)->required(),
                'paid_on' => $schema->string()->required(),
                'method' => $schema->string()->enum(['transfer', 'manual'])->nullable(),
                'reference' => $schema->string()->max(255)->nullable(),
            ]))->nullable(),
            'cancelled_on' => $schema->string()->nullable()->description('YYYY-MM-DD. Not together with payments.'),
        ];
    }
}
