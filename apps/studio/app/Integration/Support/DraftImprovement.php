<?php

namespace App\Integration\Support;

final readonly class DraftImprovement
{
    public const UNAVAILABLE = 'KI nicht verfügbar';

    public const REJECTED = 'KI-Text verworfen, Vorlagentext verwendet';

    public function __construct(public string $text, public bool $aiUsed, public ?string $notice = null) {}
}
