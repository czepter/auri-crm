<?php

namespace Tests\Feature;

use App\Concerns\BelongsToTenant;
use App\Crm\Models\CaseContact;
use App\Numbering\Models\NumberCounter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;

beforeEach(function () {
    Schema::create('seam_probes', function (Blueprint $table) {
        $table->id();
        $table->tenantId();
        $table->publicId();
        $table->string('label');
    });
});

afterEach(fn () => Schema::dropIfExists('seam_probes'));

it('fills the tenant id on create', function () {
    $probe = TenantProbe::create(['label' => 'first']);

    expect($probe->fresh()->tenant_id)->toBe(config('tenancy.tenant_id'));
});

it('hides rows belonging to another tenant', function () {
    TenantProbe::create(['label' => 'ours']);

    DB::table('seam_probes')->insert([
        'tenant_id' => '00000000-0000-4000-8000-00000000dead',
        'public_id' => 'aaaaaaaaaaaaaaaaaaaaaaaa',
        'label' => 'theirs',
    ]);

    expect(TenantProbe::pluck('label')->all())->toBe(['ours']);
});

it('applies BelongsToTenant to every domain model outside the explicit allowlist', function () {
    $allowlist = [
        // Join-table pivot between tenant-scoped ClientCase and Contact.
        CaseContact::class,
        // Atomic sequence rows keyed explicitly on (tenant_id, document_type, year, counter) by the allocator.
        NumberCounter::class,
    ];

    $root = app_path().'/';
    $withoutTenant = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root)) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $class = 'App\\'.str_replace('/', '\\', substr($file->getPathname(), strlen($root), -4));
        if (! class_exists($class)) {
            continue;
        }

        $reflection = new ReflectionClass($class);
        if ($reflection->isAbstract() || ! $reflection->isSubclassOf(Model::class)) {
            continue;
        }

        if (! in_array(BelongsToTenant::class, class_uses_recursive($class), true)) {
            $withoutTenant[] = $class;
        }
    }

    expect($withoutTenant)->toEqualCanonicalizing($allowlist);
});
