<?php

use App\Enums\StaffRole;
use App\Models\StudioSettings;
use App\Settings\Actions\UpdateStudioSetting;
use App\Settings\Jobs\ReadStudioSettingsJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::store('redis')->flush();
});

it('makes a write visible to a completely fresh resolver instance, with no cache-clear command', function () {
    $owner = staffMember(StaffRole::Admin);

    expect(StudioSettings::current()->display_name)->toBeNull();

    app(UpdateStudioSetting::class)('display_name', 'Atelier Nordlicht', $owner);

    expect(StudioSettings::current()->display_name)->toBe('Atelier Nordlicht');
});

it('lets a job popped by a real queue worker read a setting the web process changed', function () {
    $owner = staffMember(StaffRole::Admin);

    app(UpdateStudioSetting::class)('display_name', 'Atelier Nordlicht', $owner);

    ReadStudioSettingsJob::dispatch()->onConnection('database')->onQueue('settings-runtime-test');

    Artisan::call('queue:work', [
        'connection' => 'database',
        '--queue' => 'settings-runtime-test',
        '--once' => true,
        '--tries' => 1,
    ]);

    expect(DB::table('failed_jobs')->count())->toBe(0)
        ->and(Cache::store('redis')->get(ReadStudioSettingsJob::CACHE_KEY))->toBe('Atelier Nordlicht');
});

it('replaces a cached __PHP_Incomplete_Class left behind by a moved model namespace', function () {
    $key = 'studio_settings:'.config('tenancy.tenant_id');
    Cache::store('redis')->put(
        $key,
        unserialize('O:34:"App\\Settings\\Models\\StudioSettings":0:{}', ['allowed_classes' => false]),
        3600,
    );

    expect(Cache::store('redis')->get($key))->toBeInstanceOf(__PHP_Incomplete_Class::class);

    $settings = StudioSettings::current();

    expect($settings)->toBeInstanceOf(StudioSettings::class)
        ->and(Cache::store('redis')->get($key))->toBeInstanceOf(StudioSettings::class);
});
