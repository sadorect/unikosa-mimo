<?php

use App\Support\LegalCopy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Adds the paragraphs the privacy policy was missing and takes the old
 * noreply@sadorect.com mailbox off the contact page. Both are admin-editable
 * text, so each change applies only if the text still needs it.
 */
return new class extends Migration
{
    public function up(): void
    {
        $policy = DB::table('settings')->where('key', 'legal_privacy_policy')->value('value');
        if (is_string($policy) && $policy !== '') {
            DB::table('settings')->where('key', 'legal_privacy_policy')
                ->update(['value' => LegalCopy::withPrivacyAdditions($policy)]);
        }

        $contact = DB::table('settings')->where('key', 'contact_page_content')->value('value');
        if (is_string($contact) && str_contains($contact, 'noreply@sadorect.com')) {
            DB::table('settings')->where('key', 'contact_page_content')
                ->update(['value' => LegalCopy::contactIntro()]);
        }
    }

    public function down(): void
    {
        // Text edits are not reversed.
    }
};
