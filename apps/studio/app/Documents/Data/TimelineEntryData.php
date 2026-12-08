<?php

namespace App\Documents\Data;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** One line of a document's Verlauf. The frontend words it as `timeline.<kind>`. */
#[TypeScript]
class TimelineEntryData extends Data
{
    /**
     * @param  ?int  $count  Fassung number, or how often a document was opened
     * @param  string|null  $id  hook for what the page hangs under the entry
     */
    public function __construct(
        public string $kind,
        public ?string $on = null,
        public ?string $detail = null,
        public ?int $amount = null,
        public ?int $count = null,
        public ?string $href = null,
        public bool $next = false,
        public ?string $id = null,
    ) {}

    public static function at(string $kind, ?CarbonInterface $on, ?string $detail = null, ?int $amount = null, ?int $count = null, ?string $id = null): self
    {
        return new self($kind, $on?->toIso8601String(), $detail, $amount, $count, id: $id);
    }

    public static function next(string $kind, string $href): self
    {
        return new self($kind, href: $href, next: true);
    }

    /**
     * @param  list<self>  $entries  in the order they happened
     * @return list<self> next steps first, then newest to oldest
     */
    public static function newestFirst(array $entries): array
    {
        $entries = collect($entries);

        return [
            ...$entries->filter(fn (self $entry) => $entry->next)->all(),
            ...$entries->reject(fn (self $entry) => $entry->next)
                ->sortBy(fn (self $entry) => $entry->on === null ? 0 : CarbonImmutable::parse($entry->on)->getTimestamp())
                ->reverse()
                ->all(),
        ];
    }
}
