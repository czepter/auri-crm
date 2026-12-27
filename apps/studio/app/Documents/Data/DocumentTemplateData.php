<?php

namespace App\Documents\Data;

use App\Documents\Models\DocumentTemplate;
use App\Documents\Support\InlineHtmlSanitizer;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class DocumentTemplateData extends Data
{
    public function __construct(
        public string $id,
        public string $name,
        public ?string $subject,
        public string $body,
        /** @var array<string, mixed>|null */
        public ?array $blocks,
        public int $version,
        public string $type,
        public string $typeLabel,
        public ?string $shootKind,
    ) {}

    public static function fromModel(DocumentTemplate $template): self
    {
        return new self(
            id: $template->public_id,
            name: $template->name,
            subject: $template->subject,
            body: InlineHtmlSanitizer::document($template->body, keepMergeHref: true) ?? '',
            blocks: is_array($template->blocks) ? InlineHtmlSanitizer::blocks($template->blocks) : null,
            version: $template->version,
            type: $template->type->value,
            typeLabel: $template->type->label(),
            shootKind: $template->shoot_kind,
        );
    }
}
