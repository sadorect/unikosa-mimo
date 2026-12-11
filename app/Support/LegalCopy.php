<?php

namespace App\Support;

/**
 * Wording the platform's own behaviour requires the legal pages to state.
 * Applied by a data migration (so an edited policy is added to, never
 * replaced) and used by the seeder for fresh installs.
 */
class LegalCopy
{
    /** Heading used to tell whether the additions are already in the policy. */
    public const PRIVACY_MARKER = 'Search records';

    public static function privacyAdditions(): string
    {
        return <<<'HTML'
            <h2>Who can see your details</h2>
            <p>Set coordinators, members appointed to approve sign-ups for a graduating set, can see the name, email address, set, chapter and sign-up status of the members of their own set. They can also email their set through the platform. Only administrators can edit, merge, import or delete accounts or export the full member list; a coordinator can export only the list for their own set, and the details shown in it follow each member's privacy settings. You can turn off those emails with &ldquo;Email me messages my set coordinator sends to the whole set&rdquo; in the Notifications part of your Profile.</p>
            <h2>Search records</h2>
            <p>When you search the member directory, the business directory, the job board, the site, or the claim-a-profile page, we record what was searched for, when, and who searched (for signed-out visitors, their IP address). We use these records to spot misuse and to understand what members are looking for. They are visible only to administrators and are deleted automatically after a year.</p>
            <h2>Hire an alumnus listings and CVs</h2>
            <p>A &ldquo;hire an alumnus&rdquo; listing appears only if you switch it on, and you can switch it off at any time. CVs you upload are stored privately and are not available at a public web address.</p>
            <h2>Records from the alumni registration form</h2>
            <p>If you were registered from the alumni registration form, the answers you gave are kept on your record for administrators only, and you are shown your record when you claim your profile.</p>
            <h2>Contact messages</h2>
            <p>Messages sent through the contact form are stored with your name, email address and IP address so that we can reply and prevent abuse.</p>
            <h2>Administrative activity log</h2>
            <p>We keep an internal log of sensitive administrative actions, for example changes to staff permissions, an administrator signing in as a member to help with support, and profile claims. The log records who did what and when, and is visible only to super administrators.</p>
            HTML;
    }

    /** The contact page introduction: no mailbox is advertised, the form and WhatsApp are the ways in. */
    public static function contactIntro(): string
    {
        return '<p>Have a question, need help with your account, or want to report an issue? Send us a message with the form below'
            .' or chat with us on WhatsApp, and a member of the team will get back to you.</p>';
    }

    public static function withPrivacyAdditions(string $policy): string
    {
        if (str_contains($policy, self::PRIVACY_MARKER)) {
            return $policy;
        }

        return rtrim($policy)."\n".self::privacyAdditions();
    }
}
