<?php

namespace App\Support;

use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Types\ObjectType;
use Dedoc\Scramble\Support\Generator\Types\StringType;
use SplObjectStorage;

/**
 * Scramble prints a `prohibited` field as an optional string, which reads as an
 * invitation. A line's `vat_rate` is refused everywhere but on imports, where it
 * is an integer.
 */
final class DropProhibitedFields
{
    public function __invoke(OpenApi $document): void
    {
        $this->walk($document, new SplObjectStorage);
    }

    private function walk(mixed $node, SplObjectStorage $seen): void
    {
        if (is_object($node)) {
            if ($seen->offsetExists($node)) {
                return;
            }
            $seen->offsetSet($node);

            if ($node instanceof ObjectType && ($node->properties['vat_rate'] ?? null) instanceof StringType) {
                unset($node->properties['vat_rate']);
            }

            $node = get_object_vars($node);
        }

        if (is_array($node)) {
            foreach ($node as $child) {
                $this->walk($child, $seen);
            }
        }
    }
}
