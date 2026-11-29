<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('profile_privacy', function (Blueprint $table) {
            $table->boolean('notify_business_inapp')->default(true);
            $table->boolean('notify_business_email')->default(false);
        });

        // Tells a first appearance from a later change.
        Schema::table('business_listings', function (Blueprint $table) {
            $table->timestamp('announced_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('profile_privacy', function (Blueprint $table) {
            $table->dropColumn(['notify_business_inapp', 'notify_business_email']);
        });

        Schema::table('business_listings', function (Blueprint $table) {
            $table->dropColumn('announced_at');
        });
    }
};
