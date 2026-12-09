<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Added here rather than by reseeding: EmailTemplatesSeeder overwrites every
     * template, and the live ones may have been edited in the admin panel.
     */
    public function up(): void
    {
        if (DB::table('email_templates')->where('key', 'claim_invitation')->exists()) {
            return;
        }

        $template = \Database\Seeders\EmailTemplatesSeeder::CLAIM_INVITATION;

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

    public function down(): void
    {
        DB::table('email_templates')->where('key', 'claim_invitation')->delete();
    }
};
