<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per badge a member holds. Kept, not worked out on the fly, so
        // a member is congratulated once and a badge given by hand later fits
        // the same table.
        Schema::create('member_badges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('badge', 40);
            $table->timestamp('awarded_at');
            $table->timestamps();
            $table->unique(['user_id', 'badge']);
        });

        // Off unless the member switches it on: appearing on a public ranking is
        // their choice.
        Schema::table('profile_privacy', function (Blueprint $table) {
            $table->boolean('show_on_leaderboard')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('profile_privacy', function (Blueprint $table) {
            $table->dropColumn('show_on_leaderboard');
        });
        Schema::dropIfExists('member_badges');
    }
};
