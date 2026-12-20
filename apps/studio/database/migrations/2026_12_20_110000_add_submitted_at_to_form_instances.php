<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** AURIC-180: the client's one submit hands the questionnaire in; the first one is the workflow event. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('form_instances', function (Blueprint $table) {
            $table->timestampTz('submitted_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('form_instances', fn (Blueprint $table) => $table->dropColumn('submitted_at'));
    }
};
