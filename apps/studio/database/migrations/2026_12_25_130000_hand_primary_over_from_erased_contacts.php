<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * AURIC-347: projects left without a mailable primary by an erasure before
 * this release. An anonymised primary still attached, or no primary row at
 * all (the erasure detached it): where exactly one other person remains and
 * stands on the client's side, they become primary. Whether a project without
 * a primary row ever had one cannot be told; the send screen names the
 * recipient before anything goes out. Safe to run again.
 */
return new class extends Migration
{
    // CaseContactRole::clientSide(), frozen: a later role must not widen what this run did.
    private const CLIENT_SIDE = ['partner', 'payer'];

    public function up(): void
    {
        $cases = DB::table('case_contacts')
            ->select('case_id')
            ->groupBy('case_id')
            ->havingRaw("count(*) filter (where role = 'primary') = 0")
            ->union(DB::table('case_contacts')
                ->join('contacts', 'contacts.id', '=', 'case_contacts.contact_id')
                ->where('case_contacts.role', 'primary')
                ->whereNotNull('contacts.dsgvo_erased_at')
                ->select('case_contacts.case_id'))
            ->pluck('case_id');

        foreach ($cases as $caseId) {
            $this->handOver($caseId);
        }
    }

    private function handOver(int $caseId): void
    {
        $rows = DB::table('case_contacts')
            ->join('contacts', 'contacts.id', '=', 'case_contacts.contact_id')
            ->where('case_contacts.case_id', $caseId)
            ->get(['case_contacts.id', 'case_contacts.contact_id', 'case_contacts.role', 'contacts.dsgvo_erased_at']);

        $erasedPrimary = $rows->first(fn ($row) => $row->role === 'primary' && $row->dsgvo_erased_at !== null);
        $remaining = $rows->whereNull('dsgvo_erased_at');
        $heir = $remaining->first(fn ($row) => in_array($row->role, self::CLIENT_SIDE, true));

        if ($heir === null || $remaining->unique('contact_id')->count() !== 1) {
            return;
        }

        // The old primary first: a partial unique index allows one per project.
        if ($erasedPrimary !== null) {
            $old = DB::table('case_contacts')->where('id', $erasedPrimary->id);
            $held = $rows->contains(fn ($row) => $row->contact_id === $erasedPrimary->contact_id && $row->role === $heir->role);

            $held ? $old->delete() : $old->update(['role' => $heir->role]);
        }

        DB::table('case_contacts')->where('id', $heir->id)->update(['role' => 'primary']);
    }

    public function down(): void
    {
        // Deliberately empty: nothing marks which roles this changed.
    }
};
