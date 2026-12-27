<?php

// Order and rules: milestone architecture-rework, #555.
// A module may use the kernel and the modules to its left. Http, Console, Mcp
// and Screens are consumer code: they may use anything, nothing may use them.
// Models may use models of any module, for Eloquent relations.

$kernel = ['App\Concerns', 'App\Support', 'App\Enums', 'App\Models', 'App\Data', 'App\Jobs', 'App\Notifications'];

$modules = [
    'App\Numbering', 'App\Documents', 'App\Media', 'App\Crm',
    'App\Catalog', 'App\Engagement', 'App\Portal', 'App\Quotes', 'App\Contracts', 'App\Payments',
    'App\Gallery', 'App\Automation', 'App\Settings', 'App\Reporting', 'App\Privacy',
    'App\Integration', 'App\Help', 'App\Releases', 'App\Staff',
];

$wiring = ['App\Http', 'App\Policies', 'App\Providers', 'App\Templates', 'App\Migration'];

// Reads names from tokens rather than through arch(): Pest's parser keeps an
// AST per file per namespace queried and ran out of 512 MB after the suite.
$violationsIn = function (string $class, string $source) use ($kernel, $modules, $wiring): array {
    $consumer = fn (string $namespace): array => [
        "$namespace\\Http", "$namespace\\Console", "$namespace\\Mcp", "$namespace\\Screens",
    ];
    $within = fn (string $name, array $prefixes): bool => array_any($prefixes, fn (string $prefix): bool => str_starts_with($name, "$prefix\\"));
    $isModel = fn (string $name): bool => str_starts_with($name, 'App\\Models\\') || str_contains($name, '\\Models\\');

    $forbidden = [...$wiring, ...array_merge(...array_map($consumer, $modules))];
    $denied = array_merge(
        array_fill_keys($kernel, [...$modules, ...$forbidden]),
        array_combine($modules, array_map(fn (int $i): array => [...array_slice($modules, $i + 1), ...$forbidden], array_keys($modules))),
    );

    $namespace = implode('\\', array_slice(explode('\\', $class), 0, 2));
    if (! isset($denied[$namespace]) || $within($class, $consumer($namespace))) {
        return [];
    }

    $tokens = PhpToken::tokenize($source);
    $count = count($tokens);
    $depth = 0;
    $aliases = [];
    $referenced = [];
    $bodyTokens = [];

    for ($i = 0; $i < $count; $i++) {
        $token = $tokens[$i];
        $text = $token->text;

        if ($text === '{' || $token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
            $depth++;
            $bodyTokens[] = $token;

            continue;
        }
        if ($text === '}') {
            $depth--;
            $bodyTokens[] = $token;

            continue;
        }
        if ($depth !== 0 || ! $token->is(T_USE)) {
            $bodyTokens[] = $token;

            continue;
        }

        $next = $i + 1;
        while ($next < $count && $tokens[$next]->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT])) {
            $next++;
        }
        if (($tokens[$next]->text ?? '(') === '(') {
            $bodyTokens[] = $token;

            continue;
        }

        $stmt = [];
        for ($j = $next; $j < $count && $tokens[$j]->text !== ';'; $j++) {
            if (! $tokens[$j]->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT])) {
                $stmt[] = $tokens[$j];
            }
        }
        $i = $j;

        $prefix = '';
        $groupPos = array_find_key($stmt, fn (PhpToken $t): bool => $t->text === '{');
        if ($groupPos !== null) {
            foreach (array_slice($stmt, 0, $groupPos) as $part) {
                if (! $part->is([T_FUNCTION, T_CONST])) {
                    $prefix .= $part->text;
                }
            }
            $prefix = ltrim($prefix, '\\');
            $endPos = array_find_key($stmt, fn (PhpToken $t): bool => $t->text === '}');
            $stmt = array_slice($stmt, $groupPos + 1, $endPos - $groupPos - 1);
        }

        $clauses = [[]];
        foreach ($stmt as $part) {
            if ($part->text === ',') {
                $clauses[] = [];
            } elseif (! $part->is([T_FUNCTION, T_CONST])) {
                $clauses[array_key_last($clauses)][] = $part;
            }
        }

        foreach ($clauses as $clause) {
            if ($clause === []) {
                continue;
            }
            $asPos = array_find_key($clause, fn (PhpToken $t): bool => $t->is(T_AS));
            $nameParts = $asPos === null ? $clause : array_slice($clause, 0, $asPos);
            $full = ltrim($prefix.implode('', array_map(fn (PhpToken $t): string => $t->text, $nameParts)), '\\');
            $alias = $asPos !== null ? $clause[$asPos + 1]->text : substr(strrchr('\\'.$full, '\\'), 1);
            $aliases[$alias] = $full;
            $referenced[] = $full;
        }
    }

    foreach ($bodyTokens as $token) {
        if (! $token->is([T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
            continue;
        }

        $name = ltrim($token->text, '\\');
        $head = $token->is(T_NAME_QUALIFIED) ? strstr($name, '\\', true) : false;
        if ($head !== false && isset($aliases[$head])) {
            $name = $aliases[$head].substr($name, strlen($head));
        }

        $referenced[] = $name;
    }

    return array_values(array_unique(array_filter(
        $referenced,
        fn (string $name): bool => ! ($isModel($class) && $isModel($name)) && $within($name, $denied[$namespace]),
    )));
};

$violations = function () use ($violationsIn): array {
    $root = dirname(__DIR__, 2).'/app/';
    $found = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root)) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $class = 'App\\'.str_replace('/', '\\', substr($file->getPathname(), strlen($root), -4));
        $bad = $violationsIn($class, file_get_contents($file->getPathname()));
        if ($bad !== []) {
            $found[$class] = $bad;
        }
    }

    return $found;
};

it('classifies every top-level directory under app/', function () use ($kernel, $modules, $wiring) {
    $directories = array_map(
        fn (string $path): string => 'App\\'.basename($path),
        glob(dirname(__DIR__, 2).'/app/*', GLOB_ONLYDIR) ?: [],
    );

    expect($directories)->toEqualCanonicalizing([...$kernel, ...$modules, ...$wiring]);
});

it('keeps every module to the kernel and the modules to its left', function () use ($violations) {
    expect($violations())->toBe([]);
});

it('catches grouped imports into a rightward module', function () use ($violationsIn) {
    expect($violationsIn(
        'App\\Quotes\\Actions\\Probe',
        '<?php namespace App\\Quotes\\Actions; use App\\Payments\\{Actions\\IssueInvoice, Support\\Foo as Bar};',
    ))->toBe(['App\\Payments\\Actions\\IssueInvoice', 'App\\Payments\\Support\\Foo']);

    expect($violationsIn(
        'App\\Quotes\\Actions\\Probe',
        '<?php namespace App\\Quotes\\Actions; use App\\{Payments\\Actions\\IssueInvoice};',
    ))->toBe(['App\\Payments\\Actions\\IssueInvoice']);

    expect($violationsIn(
        'App\\Quotes\\Actions\\Probe',
        '<?php namespace App\\Quotes\\Actions; use App\\{Payments as P}; P\\Actions\\IssueInvoice::class;',
    ))->toBe(['App\\Payments\\Actions\\IssueInvoice']);

    expect($violationsIn(
        'App\\Quotes\\Actions\\Probe',
        '<?php namespace App\\Quotes\\Actions; use App\\Crm\\{Actions\\CreateContact};',
    ))->toBe([]);
});
