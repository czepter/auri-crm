<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Visus\Cuid2\Cuid2;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('thread_participant_gaps', function (Blueprint $table) {
            $table->id();
            $table->tenantId();
            $table->publicId();

            $table->foreignId('thread_participant_id')->constrained('thread_participants')->cascadeOnDelete();
            $table->timestampTz('started_at');
            $table->unsignedBigInteger('after_message_id')->default(0);
            $table->timestampTz('ended_at')->nullable();
            $table->unsignedBigInteger('until_message_id')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'thread_participant_id']);
        });

        DB::statement(
            'create unique index thread_participant_gaps_one_open '
            .'on thread_participant_gaps (thread_participant_id) '
            .'where ended_at is null'
        );

        $now = now();
        $rows = DB::select(<<<'SQL'
            select
                tp.id as thread_participant_id,
                tp.tenant_id,
                coalesce((select max(m.id) from messages m where m.thread_id = t.id), 0) as after_message_id
            from thread_participants tp
            join threads t on t.id = tp.thread_id
            where tp.contact_id is not null
              and t.case_id is not null
              and not exists (
                  select 1
                  from case_contacts cc
                  where cc.case_id = t.case_id
                    and cc.contact_id = tp.contact_id
                    and cc.role <> 'Beschenkt'
              )
        SQL);

        foreach ($rows as $row) {
            DB::table('thread_participant_gaps')->insert([
                'tenant_id' => $row->tenant_id,
                'public_id' => (string) new Cuid2,
                'thread_participant_id' => $row->thread_participant_id,
                'started_at' => $now,
                'after_message_id' => (int) $row->after_message_id,
                'ended_at' => null,
                'until_message_id' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('thread_participant_gaps');
    }
};
