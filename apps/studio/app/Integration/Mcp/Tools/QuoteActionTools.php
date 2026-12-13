<?php

namespace App\Integration\Mcp\Tools;

use App\Integration\Mcp\ToolDefinition;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;

/**
 * #403: the admin-only quote actions and the personal service
 * recommendations the MCP audit found missing.
 */
final class QuoteActionTools
{
    /** @return list<ToolDefinition> */
    public static function definitions(): array
    {
        return [
            new ToolDefinition(
                name: 'create_quote_addendum',
                title: 'Create a quote addendum',
                description: 'Start a new draft quote beside an already-accepted one, for adding to a booking after the fact. The accepted quote stays accepted, unlike revise_quote which supersedes it. Fails if the given quote is not accepted.',
                method: 'POST',
                path: '/quotes/{quote}/addendum',
                schema: fn (JsonSchema $schema) => [
                    'quote' => $schema->string()->description('The accepted quote public id to add to')->required(),
                ],
                silent: false,
            ),

            new ToolDefinition(
                name: 'duplicate_quote',
                title: 'Duplicate a quote',
                description: 'Copy a quote’s lines, payment plan and terms into a new independent draft on the same project. Status, sent/accepted history and predecessor stay behind.',
                method: 'POST',
                path: '/quotes/{quote}/duplicate',
                schema: fn (JsonSchema $schema) => [
                    'quote' => $schema->string()->description('The quote public id to copy')->required(),
                ],
                silent: false,
            ),

            new ToolDefinition(
                name: 'delete_quote',
                title: 'Delete a quote',
                description: 'Delete a draft quote. Refused once it has been sent — a client may already hold a copy. There is no undo.',
                method: 'DELETE',
                path: '/quotes/{quote}',
                schema: fn (JsonSchema $schema) => [
                    'quote' => $schema->string()->description('The quote public id')->required(),
                ],
                annotations: ToolDefinition::OVERWRITES,
                silent: false,
                confirmation: fn (array $arguments) => 'Deleted quote '.$arguments['quote'].'.',
            ),

            new ToolDefinition(
                name: 'mark_quote_sent',
                title: 'Mark a quote sent by the studio itself',
                description: 'Record a draft quote as delivered outside the app — WhatsApp, a phone call, the studio’s own mail client. Same state change as send_quote, channel ‘self’, no client notification.',
                method: 'POST',
                path: '/quotes/{quote}/mark-sent',
                schema: fn (JsonSchema $schema) => [
                    'quote' => $schema->string()->description('The quote public id')->required(),
                ],
                annotations: ToolDefinition::OVERWRITES,
                silent: false,
            ),

            new ToolDefinition(
                name: 'adopt_quote_recipient',
                title: 'Adopt a quote’s recipient address',
                description: 'Write a quote’s recipient address (street, postcode, city) back onto its recipient contact. Fails if the quote has no recipient contact.',
                method: 'POST',
                path: '/quotes/{quote}/adopt-recipient',
                schema: fn (JsonSchema $schema) => [
                    'quote' => $schema->string()->description('The quote public id')->required(),
                ],
                annotations: ToolDefinition::OVERWRITES,
                silent: false,
            ),

            new ToolDefinition(
                name: 'save_quote_as_package',
                title: 'Save a quote as a package',
                description: 'Turn a quote, or one of its lines, into a catalogue package — the only way to write a package’s hourly rate and payment plan from here. Give `item` (a line’s id from get_case) to save just that line; omit it to save the whole quote.',
                method: 'POST',
                path: '/quotes/{quote}/save-as-package',
                schema: fn (JsonSchema $schema) => [
                    'quote' => $schema->string()->description('The quote public id')->required(),
                    'name' => $schema->string()->max(255)->description('The new package’s name')->required(),
                    'item' => $schema->string()->nullable()->description('A quote line’s id, to save only that line'),
                ],
                silent: false,
            ),

            new ToolDefinition(
                name: 'import_quote',
                title: 'Import a quote',
                description: 'Record a quote the previous system issued, keeping its own number, date and total, under a project (case_id). It draws no number, is never sent, never reaches the portal, and nothing is derived from it: no payment plan, no invoice lines, no VAT for invoices. status is sent, accepted, expired or superseded; there is no declined, use expired. accepted_on only with accepted. total is the gross in cents and always wins; give vat_rate for one rate, or items (net unit_price, may be negative) or tax_lines for several. A repeated number with the same date and total returns the existing quote (created false); other figures are refused with 409. Returns upload.url when no file came along: POST the file there as multipart form field "file" (PDF, JPG or PNG, at most 10 MB) without a bearer token. The URL works once and for 15 minutes; create_quote_upload_link issues a new one. get_case reads it back with imported true.',
                method: 'POST',
                path: '/quotes/import',
                schema: fn (JsonSchema $schema) => self::importFields($schema),
                annotations: ToolDefinition::ADDS,
                silent: false,
                structure: fn (array $body) => ['quote' => $body['data'], 'created' => $body['created'], 'upload' => $body['upload']],
            ),

            new ToolDefinition(
                name: 'update_imported_quote',
                title: 'Update an imported quote',
                description: 'Replace an imported quote with the figures given. Own quotes are refused.',
                method: 'PUT',
                path: '/quotes/{quote}/import',
                schema: fn (JsonSchema $schema) => [
                    'quote' => $schema->string()->description('The quote public id')->required(),
                    ...self::importFields($schema),
                ],
                annotations: ToolDefinition::OVERWRITES,
                silent: false,
                structure: fn (array $body) => ['quote' => $body['data'], 'upload' => $body['upload']],
            ),

            new ToolDefinition(
                name: 'delete_imported_quote',
                title: 'Delete an imported quote',
                description: 'Delete an imported quote with its file. There is no undo. Own quotes are refused.',
                method: 'DELETE',
                path: '/quotes/{quote}/import',
                schema: fn (JsonSchema $schema) => [
                    'quote' => $schema->string()->description('The quote public id')->required(),
                ],
                annotations: ToolDefinition::OVERWRITES,
                silent: false,
                confirmation: fn (array $arguments) => 'Deleted imported quote '.$arguments['quote'].'.',
            ),

            new ToolDefinition(
                name: 'create_quote_upload_link',
                title: 'Create an upload link for an imported quote',
                description: 'A new upload URL for an imported quote that has no file yet.',
                method: 'POST',
                path: '/quotes/{quote}/upload-link',
                schema: fn (JsonSchema $schema) => [
                    'quote' => $schema->string()->description('The quote public id')->required(),
                ],
                annotations: ToolDefinition::ADDS,
                structure: fn (array $body) => ['upload' => $body['upload']],
            ),

            new ToolDefinition(
                name: 'list_service_suggestions',
                title: 'List a contact’s service suggestions',
                description: 'Lists the packages this studio has personally suggested to a contact — what suggest_service writes, and what the contact sees in their portal.',
                method: 'GET',
                path: '/contacts/{contact}/service-suggestions',
                schema: fn (JsonSchema $schema) => [
                    'contact' => $schema->string()->description('The contact public id')->required(),
                ],
                annotations: ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ),

            new ToolDefinition(
                name: 'suggest_service',
                title: 'Suggest a service to a contact',
                description: 'Personally recommend a package to a contact, with an optional note — what shows in their portal. The package must be offered there (portal_offered on the package); suggesting the same package again replaces the note rather than adding a second suggestion.',
                method: 'POST',
                path: '/contacts/{contact}/service-suggestions',
                schema: fn (JsonSchema $schema) => [
                    'contact' => $schema->string()->description('The contact public id')->required(),
                    'package' => $schema->string()->description('The package public id — must have portal_offered set')->required(),
                    'note' => $schema->string()->max(2000)->nullable(),
                ],
                silent: false,
            ),

            new ToolDefinition(
                name: 'delete_service_suggestion',
                title: 'Delete a service suggestion',
                description: 'Withdraw a personal service suggestion from a contact’s portal. There is no undo.',
                method: 'DELETE',
                path: '/service-suggestions/{suggestion}',
                schema: fn (JsonSchema $schema) => [
                    'suggestion' => $schema->string()->description('The service suggestion public id, from list_service_suggestions')->required(),
                ],
                annotations: ToolDefinition::OVERWRITES,
                silent: false,
                confirmation: fn (array $arguments) => 'Deleted service suggestion '.$arguments['suggestion'].'.',
            ),
        ];
    }

    /** @return array<string, mixed> */
    private static function importFields(JsonSchema $schema): array
    {
        return [
            'number' => $schema->string()->max(64)->description('The number the previous system gave it')->required(),
            'case_id' => $schema->string()->description('Project public id')->required(),
            'sent_on' => $schema->string()->description('YYYY-MM-DD, never in the future')->required(),
            'valid_until' => $schema->string()->nullable()->description('YYYY-MM-DD'),
            'status' => $schema->string()->enum(['sent', 'accepted', 'expired', 'superseded'])->required(),
            'accepted_on' => $schema->string()->nullable()->description('YYYY-MM-DD, only with status accepted'),
            ...Arr::only(InvoiceTools::importFields($schema), ['total', 'vat_rate', 'items', 'discount_type', 'discount_value']),
            'tax_lines' => $schema->array()->items($schema->object([
                'rate' => $schema->integer()->min(0)->max(10000)->required(),
                'net' => $schema->integer()->required(),
                'vat' => $schema->integer()->required(),
            ]))->nullable()->description('Net and VAT per rate in cents, as printed on the quote.'),
        ];
    }
}
