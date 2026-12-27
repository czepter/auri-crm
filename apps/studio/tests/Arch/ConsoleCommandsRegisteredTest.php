<?php

use Illuminate\Console\Application;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

uses(TestCase::class);

it('registers every domain console command in Artisan', function () {
    $registered = array_map(get_class(...), Artisan::all());
    $missing = [];

    foreach (glob(app_path('*/Console/Commands/*.php')) ?: [] as $path) {
        $class = 'App\\'.str_replace('/', '\\', substr($path, strlen(app_path()) + 1, -4));

        if (class_exists($class)
            && is_subclass_of($class, Command::class)
            && ! (new ReflectionClass($class))->isAbstract()
            && ! in_array($class, $registered, true)) {
            $missing[] = $class;
        }
    }

    expect($missing)->toBe([]);
});

it('resolves every scheduled command to a registered Artisan command', function () {
    $registered = Artisan::all();
    $prefix = Application::formatCommandString('');
    $unresolved = [];
    $checked = 0;

    foreach (app(Schedule::class)->events() as $event) {
        if ($event->command === null) {
            continue;
        }

        $checked++;
        $tail = str_starts_with($event->command, $prefix)
            ? substr($event->command, strlen($prefix))
            : $event->command;
        $name = trim((string) strtok(ltrim($tail), ' '), "'\"");

        if (! array_key_exists($name, $registered)) {
            $unresolved[] = $name;
        }
    }

    expect($checked)->toBeGreaterThan(0)
        ->and($unresolved)->toBe([]);
});
