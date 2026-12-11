<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('profile_privacy', function (Blueprint $table) {
            // Emails a set coordinator sends to their whole set. On by default;
            // a member can switch it off from their Profile.
            $table->boolean('notify_set_messages')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('profile_privacy', function (Blueprint $table) {
            $table->dropColumn('notify_set_messages');
        });
    }
};
