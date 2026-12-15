<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Members who signed up themselves were stored as "not claimed", a state meant
 * only for imported records nobody has taken over yet. claimed_at stays empty:
 * they never went through the claim step.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')
            ->where('imported', false)
            ->where('account_claimed', false)
            ->update(['account_claimed' => true]);
    }

    public function down(): void
    {
        // Not reversible by design: claimed self-signups are indistinguishable
        // from these afterwards, and false was never correct for them.
    }
};
