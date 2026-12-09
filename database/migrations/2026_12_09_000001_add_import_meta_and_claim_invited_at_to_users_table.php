<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Everything an imported record carried that has no column of its own.
            // Admin-only: User::$visible never lists it.
            $table->json('import_meta')->nullable()->after('claimed_at');
            // When an administrator last emailed this imported member the claim link.
            $table->timestamp('claim_invited_at')->nullable()->after('import_meta');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['import_meta', 'claim_invited_at']);
        });
    }
};
