<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('form_instances', function (Blueprint $table) {
            $table->string('share_token', 40)->nullable()->unique()->after('public_id');
        });

        // FormInstance::booted() only stamps a token on create.
        DB::table('form_instances')->whereNull('share_token')->orderBy('id')->each(function ($instance) {
            DB::table('form_instances')->where('id', $instance->id)->update(['share_token' => Str::random(40)]);
        });
    }

    public function down(): void
    {
        Schema::table('form_instances', function (Blueprint $table) {
            $table->dropColumn('share_token');
        });
    }
};
