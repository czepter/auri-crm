<?php

namespace App\Catalog\Support;

use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use Dom\Text;
use Illuminate\Support\Str;

/**
 * Reads priced offers out of a studio's website: schema.org JSON-LD first,
 * otherwise headings followed by a euro price. Prices are cents as printed.
 */
class PackageExtractor
{
    private const PRICE = '/(?:(?:€|\bEUR)\s*(?<a>\d{1,3}(?:[. \x{00A0}\x{202F}]\d{3})+|\d{1,7})(?:,(?<ac>\d{2}|[-–]))?|(?<![\d.,])(?<b>\d{1,3}(?:[. \x{00A0}\x{202F}]\d{3})+|\d{1,7})(?:,(?<bc>\d{2}|[-–]))?\s*(?:€|EUR\b|Euro\b))/u';

    private const SKIPPED = ['script', 'style', 'noscript', 'template', 'nav', 'footer', 'svg'];

    private const BLOCKS = ['address', 'article', 'aside', 'blockquote', 'body', 'dd', 'div', 'dl', 'dt', 'figure', 'header', 'main', 'ol', 'p', 'section', 'table', 'tbody', 'td', 'th', 'tr', 'ul'];

    /** @var list<array{level: int, name: string, price: ?int, services: list<string>}> */
    private array $sections = [];

    private string $buffer = '';

    /** @return list<array{name: string, description: ?string, price: int, services: list<string>}> */
    public function __invoke(string $html): array
    {
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);

        $packages = $this->fromJsonLd($document) ?: $this->fromHeadings($document);

        return collect($packages)
            ->unique(fn (array $package) => $package['name'].'|'.$package['price'])
            ->take(30)
            ->values()
            ->all();
    }

    private function fromJsonLd(HTMLDocument $document): array
    {
        $found = [];

        foreach ($document->querySelectorAll('script[type="application/ld+json"]') as $script) {
            $this->walkJson(json_decode($script->textContent, true), $found);
        }

        return $found;
    }

    private function walkJson(mixed $node, array &$found): void
    {
        if (! is_array($node)) {
            return;
        }

        if (array_intersect((array) ($node['@type'] ?? []), ['Offer', 'Product', 'Service'])) {
            $name = $node['name'] ?? $node['itemOffered']['name'] ?? null;
            $price = $this->jsonPrice($node);

            if (is_string($name) && trim($name) !== '' && $price !== null) {
                $description = $node['description'] ?? $node['itemOffered']['description'] ?? null;

                $found[] = [
                    'name' => $this->clean($name, 255),
                    'description' => is_string($description) ? $this->clean($description, 2000) : null,
                    'price' => $price,
                    'services' => [],
                ];

                return;
            }
        }

        foreach ($node as $child) {
            $this->walkJson($child, $found);
        }
    }

    private function jsonPrice(array $node): ?int
    {
        $offers = $node['offers'] ?? [];
        $offers = array_is_list((array) $offers) ? (array) $offers : [$offers];

        // Offers with names of their own are separate packages and are picked up further down.
        $own = array_filter($offers, fn (mixed $offer) => is_array($offer) && ! isset($offer['name']));

        foreach ([$node, ...array_values($own)] as $source) {
            $spec = $source['priceSpecification'] ?? [];

            if (($source['priceCurrency'] ?? $spec['priceCurrency'] ?? 'EUR') !== 'EUR') {
                continue;
            }

            $value = $source['price'] ?? $source['lowPrice'] ?? $spec['price'] ?? null;

            if (is_string($value) && str_contains($value, ',')) {
                $value = str_replace(['.', ','], ['', '.'], $value);
            }

            if (is_numeric($value) && $value > 0 && $value < 10_000_000) {
                return (int) round($value * 100);
            }
        }

        return null;
    }

    private function fromHeadings(HTMLDocument $document): array
    {
        $this->sections = [];
        $this->buffer = '';

        if ($document->body !== null) {
            $this->walk($document->body);
            $this->flush();
        }

        $packages = [];
        $level = 0;

        foreach ($this->sections as $section) {
            if ($section['price'] !== null && $section['name'] !== '') {
                $packages[] = $section;
                $level = $section['level'];
            } elseif ($packages !== [] && $section['level'] > $level) {
                // A subheading such as "Enthalten" still belongs to the package above it.
                array_push($packages[array_key_last($packages)]['services'], ...$section['services']);
            } else {
                $level = 6;
            }
        }

        return array_map(fn (array $package) => [
            'name' => $package['name'],
            'description' => null,
            'price' => $package['price'],
            'services' => $package['services'],
        ], $packages);
    }

    private function walk(Node $node): void
    {
        foreach ($node->childNodes as $child) {
            if ($child instanceof Text) {
                $this->buffer .= $child->textContent;

                continue;
            }

            if (! $child instanceof Element || in_array($tag = strtolower($child->tagName), self::SKIPPED, true)) {
                continue;
            }

            if (preg_match('/^h([1-6])$/', $tag, $heading)) {
                $this->flush();
                $this->open((int) $heading[1], $child->textContent);
            } elseif ($tag === 'li' && $child->querySelector('h1,h2,h3,h4,h5,h6,ul,ol') === null) {
                $this->flush();
                $this->item($child->textContent);
            } elseif ($tag === 'br') {
                $this->buffer .= ' ';
            } elseif ($tag === 'li' || in_array($tag, self::BLOCKS, true)) {
                $this->flush();
                $this->walk($child);
                $this->flush();
            } else {
                $this->walk($child);
            }
        }
    }

    private function open(int $level, string $text): void
    {
        $name = $this->clean($text, 255);
        $price = $this->price($name);

        if ($price !== null) {
            $name = trim(preg_replace([self::PRICE, '/\b(?:ab|nur)\b\s*$/iu'], '', $name), " \t–—-|:·,()");
        }

        $this->sections[] = ['level' => $level, 'name' => $name, 'price' => $price, 'services' => []];
    }

    private function item(string $text): void
    {
        $text = $this->clean($text, 255);
        $last = array_key_last($this->sections);

        if ($last === null || $text === '') {
            return;
        }

        $price = $this->price($text);
        $bare = trim(preg_replace([self::PRICE, '/\b(?:ab|nur|preis)\b/iu'], '', $text), ' :–—-.*') === '';

        if ($price !== null && $bare) {
            $this->sections[$last]['price'] ??= $price;
        } else {
            $this->sections[$last]['services'][] = $text;
        }
    }

    private function flush(): void
    {
        $last = array_key_last($this->sections);

        if ($last !== null) {
            $this->sections[$last]['price'] ??= $this->price($this->buffer);
        }

        $this->buffer = '';
    }

    private function price(string $text): ?int
    {
        if (! preg_match(self::PRICE, $text, $match, PREG_UNMATCHED_AS_NULL)) {
            return null;
        }

        $euros = (int) preg_replace('/\D/', '', $match['a'] ?? $match['b']);
        $cents = (int) ($match['ac'] ?? $match['bc'] ?? 0);

        return $euros > 0 ? $euros * 100 + $cents : null;
    }

    private function clean(string $text, int $limit): string
    {
        return Str::substr(Str::squish(strip_tags($text)), 0, $limit);
    }
}
