<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * How each member came in: website, invite, app, admin or import (see App\Support\JoinRoute).
 * Existing rows are filled in from what is already known; the rest stay NULL
 * ("signed up themselves", website or app, which was not recorded before).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('joined_via', 20)->nullable()->after('invited_by_id');
        });

        DB::table('users')->where('imported', true)->update(['joined_via' => 'import']);
        DB::table('users')->where('imported', false)->whereNotNull('invited_by_id')->update(['joined_via' => 'invite']);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('joined_via');
        });
    }
};
