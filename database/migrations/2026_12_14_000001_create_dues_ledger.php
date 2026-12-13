<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * Annual dues as a per-member ledger.
 *
 * Every amount is in kobo. A positive entry is money owed (a charge), a
 * negative one is money in (a payment or credit), so a member's balance is
 * simply the sum of their entries.
 */
return new class extends Migration
{
    public function up(): void
    {
        // The yearly rate in force from a year onwards. The rate for any year is
        // the row with the greatest from_year that is not after it.
        Schema::create('dues_rates', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('from_year')->unique();
            $table->unsignedBigInteger('annual_amount');
            $table->timestamps();
        });

        // The association's 2022/23 dues record (one row per name on the list),
        // kept as it was received so each figure can be traced back to it.
        Schema::create('dues_opening_records', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('set_year');
            $table->unsignedSmallInteger('sn');
            $table->string('name');
            $table->bigInteger('amount_due');
            $table->string('note')->nullable();
            $table->foreignId('user_id')->nullable()->unique()->constrained()->nullOnDelete();
            // A close-but-not-exact name match from the import, for a person to confirm.
            $table->foreignId('suggested_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('linked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('linked_at')->nullable();
            $table->timestamps();
            $table->unique(['set_year', 'sn']);
        });

        Schema::create('dues_ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // registration | annual | opening | payment | adjustment
            $table->string('kind', 20);
            $table->unsignedSmallInteger('year')->nullable();
            // Set only on entries the ledger generates itself ("registration",
            // "annual:2019", "opening"), so it can never charge the same thing twice.
            $table->string('charge_key', 32)->nullable();
            $table->bigInteger('amount');
            $table->string('description');
            $table->date('paid_on')->nullable();
            $table->string('method', 20)->nullable();
            $table->string('reference')->nullable();
            $table->foreignId('dues_opening_record_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'charge_key']);
            $table->index(['user_id', 'kind']);
        });

        $now = now();
        DB::table('dues_rates')->insert([
            ['from_year' => 1900, 'annual_amount' => 20000, 'created_at' => $now, 'updated_at' => $now],
            ['from_year' => 2018, 'annual_amount' => 100000, 'created_at' => $now, 'updated_at' => $now],
        ]);

        foreach ([
            'dues_registration_fee' => '200000',
            'dues_record_year' => '2023',
            'dues_bank_name' => 'Zenith Bank Plc',
            'dues_account_number' => '1227893558',
            'dues_account_name' => 'UNITY IKERE OLD STUDENTS ASSOCIATION (NATIONAL)',
            'dues_contact_email' => 'accounts@unikosa.org',
        ] as $key => $value) {
            if (! DB::table('settings')->where('key', $key)->exists()) {
                DB::table('settings')->insert(['key' => $key, 'value' => $value, 'group' => 'dues', 'created_at' => $now, 'updated_at' => $now]);
            }
        }

        // New permissions. Set coordinators get nothing by default: a super
        // admin can tick "view set dues balances" for them on the Roles page.
        foreach (['view dues balances', 'view set dues balances', 'manage dues'] as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }
        foreach (['super_admin' => ['view dues balances', 'view set dues balances', 'manage dues'], 'finance_admin' => ['view dues balances', 'manage dues']] as $role => $perms) {
            Role::where('name', $role)->where('guard_name', 'web')->first()?->givePermissionTo($perms);
        }
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::dropIfExists('dues_ledger_entries');
        Schema::dropIfExists('dues_opening_records');
        Schema::dropIfExists('dues_rates');
        DB::table('settings')->where('group', 'dues')->delete();
        Permission::whereIn('name', ['view dues balances', 'view set dues balances', 'manage dues'])->delete();
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
