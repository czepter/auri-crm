<?php

namespace App\Integration\Mcp\Tools;

use App\Documents\Enums\LegacyDocumentType;
use App\Integration\Mcp\ToolDefinition;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/**
 * Contracts and other files the studio holds outside the app —
 * `scope:manage_contracts` on the api surface, like InvoiceTools.
 */
final class LegacyDocumentTools
{
    /** @return list<ToolDefinition> */
    public static function definitions(): array
    {
        $types = array_map(fn (LegacyDocumentType $type) => $type->value, LegacyDocumentType::cases());

        return [
            new ToolDefinition(
                name: 'list_documents',
                title: 'List uploaded documents',
                description: 'Uploaded contracts and other files, oldest id first. Imported invoices are read with list_invoices.',
                method: 'GET',
                path: '/documents',
                schema: fn (JsonSchema $schema) => [
                    'cursor' => $schema->string()->description('Opaque cursor from a previous call\'s nextCursor.'),
                    'type' => $schema->string()->enum($types),
                    'contact_id' => $schema->string()->description('The contact public id'),
                    'case_id' => $schema->string()->description('The case public id'),
                ],
                annotations: ToolDefinition::READ,
                structure: fn (array $body) => ['documents' => $body['data'], 'nextCursor' => $body['meta']['next_cursor']],
            ),

            new ToolDefinition(
                name: 'create_document',
                title: 'Create a document',
                description: 'File a contract or other document that exists outside the app, keeping its own number and date. It draws no number and counts in no report. Name a contact, a case or both; with a case alone its primary contact is used. amount is gross cents. For an invoice use import_invoice. Returns upload.url: POST the file there as multipart form field "file" (PDF, JPG or PNG, at most 10 MB) without a bearer token. The URL works once and for 15 minutes; create_document_upload_link issues a new one.',
                method: 'POST',
                path: '/documents',
                schema: fn (JsonSchema $schema) => [
                    'type' => $schema->string()->enum($types)->required(),
                    'number' => $schema->string()->description('The number the previous system gave it')->nullable(),
                    'issued_on' => $schema->string()->description('YYYY-MM-DD')->required(),
                    'amount' => $schema->integer()->description('Gross, in cents')->nullable(),
                    'contact_id' => $schema->string()->description('The contact public id')->nullable(),
                    'case_id' => $schema->string()->description('The case public id')->nullable(),
                    'note' => $schema->string()->nullable(),
                ],
                annotations: ToolDefinition::ADDS,
                silent: false,
                structure: fn (array $body) => ['document' => $body['data'], 'upload' => $body['upload']],
            ),

            new ToolDefinition(
                name: 'create_document_upload_link',
                title: 'Create an upload link for a document',
                description: 'A new upload URL for a document that has no file yet.',
                method: 'POST',
                path: '/documents/{document}/upload-link',
                schema: fn (JsonSchema $schema) => [
                    'document' => $schema->string()->description('The document public id')->required(),
                ],
                annotations: ToolDefinition::ADDS,
                structure: fn (array $body) => ['upload' => $body['upload']],
            ),

            new ToolDefinition(
                name: 'delete_document',
                title: 'Delete a document',
                description: 'Delete a document and its file. There is no undo.',
                method: 'DELETE',
                path: '/documents/{document}',
                schema: fn (JsonSchema $schema) => [
                    'document' => $schema->string()->description('The document public id')->required(),
                ],
                annotations: ToolDefinition::OVERWRITES,
                silent: false,
                confirmation: fn (array $arguments) => 'Deleted document '.$arguments['document'].'.',
            ),
        ];
    }
}
