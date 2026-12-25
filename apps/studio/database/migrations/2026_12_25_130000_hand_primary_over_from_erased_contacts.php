<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * AURIC-347: an erasure before it left the anonymised contact as primary.
 * Where exactly one other person remains, the two swap roles; safe to run
 * again.
 */
return new class extends Migration
{
    public function up(): void
    {
        $stale = DB::table('case_contacts')
            ->join('contacts', 'contacts.id', '=', 'case_contacts.contact_id')
            ->where('case_contacts.role', 'primary')
            ->whereNotNull('contacts.dsgvo_erased_at')
            ->get(['case_contacts.id', 'case_contacts.case_id', 'case_contacts.contact_id']);

        foreach ($stale as $erased) {
            $others = DB::table('case_contacts')
                ->join('contacts', 'contacts.id', '=', 'case_contacts.contact_id')
                ->where('case_contacts.case_id', $erased->case_id)
                ->whereNull('contacts.dsgvo_erased_at')
                ->get(['case_contacts.id', 'case_contacts.contact_id', 'case_contacts.role']);

            if ($others->unique('contact_id')->count() !== 1) {
                continue;
            }

            $next = $others->first();
            $old = DB::table('case_contacts')->where('id', $erased->id);
            $held = DB::table('case_contacts')
                ->where(['case_id' => $erased->case_id, 'contact_id' => $erased->contact_id, 'role' => $next->role])
                ->exists();

            $held ? $old->delete() : $old->update(['role' => $next->role]);
            DB::table('case_contacts')->where('id', $next->id)->update(['role' => 'primary']);
        }
    }

    public function down(): void
    {
        // Deliberately empty: nothing marks which roles this swapped.
    }
};
