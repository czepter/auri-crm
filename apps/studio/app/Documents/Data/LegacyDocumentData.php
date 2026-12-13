<?php

namespace App\Documents\Data;

use App\Documents\Models\LegacyDocument;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class LegacyDocumentData extends Data
{
    public function __construct(
        public string $id,
        public string $type,
        public string $typeLabel,
        public ?string $number,
        public string $issuedOn,
        public ?int $amount,
        public ?string $contactId,
        public ?string $contact,
        public ?string $projectId,
        public ?string $projectName,
        public ?string $note,
        public ?string $fileName,
        public bool $hasDocument,
        public string $createdAt,
    ) {}

    /** @return list<self> */
    public static function visibleTo(Builder $query, User $viewer): array
    {
        return $query->visibleTo($viewer)->with(['contact', 'case'])->newestFirst()->get()
            ->map(self::fromModel(...))->all();
    }

    public static function fromModel(LegacyDocument $document): self
    {
        return new self(
            id: $document->public_id,
            type: $document->type->value,
            typeLabel: $document->type->label(),
            number: $document->number,
            issuedOn: $document->issued_on->format('Y-m-d'),
            amount: $document->amount,
            contactId: $document->contact?->public_id,
            contact: $document->contact?->name,
            projectId: $document->case?->public_id,
            projectName: $document->case?->name,
            note: $document->note,
            fileName: $document->file_name,
            hasDocument: $document->hasFile(),
            createdAt: $document->created_at->toIso8601String(),
        );
    }
}
