<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * A studio without a zone ran its workflows on the server's zone. Studios in
 * Germany, or with no country yet (the profile form preselects Deutschland),
 * get the zone they sit in, and their waiting runs keep the wall-clock time
 * they were planned for, as MoveWaitingRunsToZone does on a later change.
 */
return new class extends Migration
{
    public function up(): void
    {
        $rows = DB::table('studio_settings')
            ->whereNull('timezone')
            ->where(fn ($query) => $query->whereNull('country')->orWhereIn('country', ['Deutschland', 'DE']));

        $tenants = $rows->pluck('tenant_id');
        $rows->update(['timezone' => 'Europe/Berlin']);

        $server = DB::getPdo()->quote(config('app.timezone'));

        foreach (['wake_at', 'wait_deadline'] as $column) {
            DB::table('workflow_runs')
                ->whereIn('tenant_id', $tenants)
                ->where('status', 'waiting')
                ->where($column, '>', now())
                ->update([$column => DB::raw("({$column} AT TIME ZONE {$server}) AT TIME ZONE 'Europe/Berlin'")]);
        }

        foreach ($tenants as $tenant) {
            Cache::store('redis')->forget("studio_settings:{$tenant}");
        }
    }

    public function down(): void {}
};
