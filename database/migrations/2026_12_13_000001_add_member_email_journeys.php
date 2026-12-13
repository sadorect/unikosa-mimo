<?php

use App\Support\EmailJourneys;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Member email journeys: consent switches, bounce and opt-out marks, invite
 * links, a log of every journey email, its editable templates, and the
 * switches that keep it all off until an admin turns it on.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('email_opt_out_at')->nullable();
            $table->timestamp('email_bounced_at')->nullable();
            $table->string('invite_code', 16)->nullable()->unique();
            $table->foreignId('invited_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('peer_reminded_at')->nullable();
        });

        Schema::table('profile_privacy', function (Blueprint $table) {
            $table->boolean('email_tips')->default(true);
            $table->boolean('email_digest')->default(true);
            $table->boolean('email_invite_asks')->default(true);
            $table->boolean('email_birthday')->default(true);
        });

        Schema::create('email_journey_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('journey', 32);
            $table->string('step', 32);
            $table->date('anchor');
            $table->string('target_url', 500)->nullable();
            $table->timestamp('sent_at');
            $table->timestamp('clicked_at')->nullable();
            $table->unique(['user_id', 'journey', 'step', 'anchor']);
            $table->index('sent_at');
        });

        // Templates are only added, never overwritten: admins may have edited them.
        foreach (EmailJourneys::templates() as $template) {
            if (DB::table('email_templates')->where('key', $template['key'])->exists()) {
                continue;
            }
            DB::table('email_templates')->insert([
                'key' => $template['key'],
                'name' => $template['name'],
                'subject' => $template['subject'],
                'body' => $template['body'],
                'variables' => json_encode($template['variables']),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // Off until an admin switches them on.
        foreach (['email_journeys_enabled' => '0', 'monthly_update_enabled' => '0'] as $key => $value) {
            if (! DB::table('settings')->where('key', $key)->exists()) {
                DB::table('settings')->insert([
                    'key' => $key, 'value' => $value, 'group' => 'email',
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('email_journey_logs');

        Schema::table('profile_privacy', function (Blueprint $table) {
            $table->dropColumn(['email_tips', 'email_digest', 'email_invite_asks', 'email_birthday']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('invited_by_id');
            $table->dropUnique(['invite_code']);
            $table->dropColumn(['email_opt_out_at', 'email_bounced_at', 'invite_code', 'peer_reminded_at']);
        });

        DB::table('email_templates')->whereIn('key', array_column(EmailJourneys::templates(), 'key'))->delete();
        DB::table('settings')->whereIn('key', ['email_journeys_enabled', 'monthly_update_enabled'])->delete();
    }
};
