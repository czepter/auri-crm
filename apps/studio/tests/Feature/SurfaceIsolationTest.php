<?php

use App\Support\Surface;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Route;

/**
 * Registers the routes for one surface into a clean collection and returns
 * their URIs. The surface gate is a claim about the route table, so it is
 * tested against the route table rather than against a response code.
 */
function urisForSurface(string $surface): array
{
    config(['surface.name' => $surface]);

    Route::setRoutes(new RouteCollection);
    Surface::registerRoutes();

    return collect(Route::getRoutes()->getRoutes())
        ->map(fn ($route) => $route->uri())
        ->sort()
        ->values()
        ->all();
}

it('registers the admin routes only on the admin surface', function () {
    expect(urisForSurface('admin'))->toContain('login')
        ->and(urisForSurface('api'))->not->toContain('login');
});

it('registers the portal routes only on the portal surface', function () {
    // The seam that matters most for the second audience: a staff route does
    // not exist in the client's process at all, so no policy has to hold it.
    expect(urisForSurface('portal'))->toContain('anmelden')
        ->and(urisForSurface('admin'))->not->toContain('anmelden')
        ->and(urisForSurface('portal'))->not->toContain('login')
        ->and(urisForSurface('portal'))->not->toContain('anfragen');
});

it('gives each surface its own session cookie', function () {
    // Two audiences sharing a cookie name on one host is how a browser comes
    // to offer a staff session to the client portal.
    expect(Surface::COOKIES)->toHaveCount(count(Surface::ALL))
        ->and(array_unique(array_values(Surface::COOKIES)))
        ->toHaveCount(count(Surface::ALL));
});

it('registers the api routes only on the api surface', function () {
    expect(urisForSurface('api'))->toContain('api/health')
        ->and(urisForSurface('admin'))->not->toContain('api/health');
});

it('gives every surface a non-empty route table', function (string $surface) {
    expect(urisForSurface($surface))->not->toBeEmpty();
})->with(Surface::ALL);

it('refuses to boot on an unknown surface name', function () {
    config(['surface.name' => 'gallery']);

    expect(fn () => Surface::registerRoutes())
        ->toThrow(InvalidArgumentException::class, 'Unknown APP_SURFACE "gallery".');
});

/**
 * Every other test in this file resets the route table with
 * Route::setRoutes(new RouteCollection) and then calls
 * Surface::registerRoutes() directly - that exercises the class's own
 * logic, but it discards whatever the real application boot produced
 * first, so it can never catch a regression in bootstrap/app.php itself
 * (e.g. if `then:` stopped being the only thing that registers routes).
 * This test makes no such call. It asserts against the route table
 * exactly as the framework's own withRouting(..., then: ...) left it for
 * the suite's default (admin) surface.
 */
it('boots with only the admin surface routes registered by the real application bootstrap', function () {
    $uris = collect(Route::getRoutes()->getRoutes())
        ->map(fn ($route) => $route->uri())
        ->all();

    expect($uris)->toContain('login')
        ->and($uris)->not->toContain('api/health');
});

it('mounts horizon on the real admin-surface bootstrap', function () {
    // Same reasoning as the test above: against the route table the real
    // bootstrap left in place, not urisForSurface()'s destructive
    // re-registration, which never touches a package's own
    // ServiceProvider::boot() and so could never catch a regression there.
    $uris = collect(Route::getRoutes()->getRoutes())->map(fn ($route) => $route->uri())->all();

    // The dashboard's catch-all route, not literally "horizon" — its API
    // routes (horizon/api/stats and friends) are gated the same way but
    // aren't the surface signal this test is after.
    expect($uris)->toContain('horizon/{view?}');
});

it('never registers horizon outside the admin surface, at a real application boot', function () {
    // urisForSurface('portal') can't answer this: it re-registers only
    // routes/{surface}.php into a fresh collection and never reboots
    // Horizon's own ServiceProvider, so it would report Horizon absent
    // whether or not bootstrap/providers.php actually scoped it. Only a
    // separate process, booted with APP_SURFACE=portal from cold, exercises
    // the real conditional.
    $result = Process::env(['APP_SURFACE' => 'portal'])
        ->path(base_path())
        ->run([PHP_BINARY, 'artisan', 'route:list', '--path=horizon']);

    expect($result->successful())->toBeTrue()
        ->and($result->output())->not->toContain('horizon');
});

/**
 * routesForSurface() wipes provider-registered routes with Route::setRoutes()
 * before re-running Surface::registerRoutes(), so an auto-discovered package
 * provider would never reach AudienceMatrixTest. Booting each surface from
 * cold with production env flags catches any route registered outside
 * routes/{surface}.php.
 */
it('registers no unexpected provider routes on a cold application boot', function (string $surface) {
    $script = <<<'PHP'
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        echo json_encode(
            collect(Illuminate\Support\Facades\Route::getRoutes()->getRoutes())
                ->map(fn ($route) => $route->uri())
                ->unique()
                ->values()
                ->all()
        );
    PHP;

    $result = Process::env([
        'APP_ENV' => 'production',
        'APP_DEBUG' => 'false',
        'APP_SURFACE' => $surface,
    ])->path(base_path())->run([PHP_BINARY, '-r', $script]);

    expect($result->successful())->toBeTrue();

    $bootedUris = collect(json_decode($result->output(), true, flags: JSON_THROW_ON_ERROR));
    $localServe = (bool) config('filesystems.disks.local.serve');

    $unexpected = $bootedUris
        ->diff(urisForSurface($surface))
        ->reject(fn (string $uri): bool => $uri === 'up')
        ->reject(fn (string $uri): bool => $surface === Surface::ADMIN && ($uri === 'horizon/{view?}' || str_starts_with($uri, 'horizon/api/')))
        // storage/{path} (storage.local) is registered by FilesystemServiceProvider only while disks.local.serve is true.
        ->reject(fn (string $uri): bool => $localServe && $uri === 'storage/{path}')
        ->values()
        ->all();

    expect($unexpected)->toBe([]);
})->with(Surface::ALL);
