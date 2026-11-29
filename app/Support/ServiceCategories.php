<?php

namespace App\Support;

/**
 * The fixed list a member picks from when listing themselves for hire.
 *
 * The keywords are searched along with the label, so that "event planner"
 * finds an event manager and "videographer" finds the video people, whatever
 * wording each of them used. Keys are stored in the database: add freely, but
 * do not rename one without migrating the rows.
 */
class ServiceCategories
{
    public const MAX_PER_LISTING = 5;

    private const ALL = [
        'photography' => ['Photography & Video', 'photographer photo videographer videography video cameraman drone'],
        'events' => ['Event Planning & Management', 'event planner planning manager management coordinator organiser organizer decorator decoration usher'],
        'catering' => ['Catering & Food', 'caterer chef cook baker cake food drinks small chops'],
        'entertainment' => ['Music, DJ & MC', 'musician band singer dj deejay mc compere host comedian entertainer'],
        'fashion_beauty' => ['Fashion, Beauty & Styling', 'tailor fashion designer stylist makeup artist hair barber beautician gele'],
        'print_design' => ['Printing, Branding & Graphic Design', 'printer printing graphic designer branding logo souvenir signage'],
        'it_web' => ['IT, Web & Software', 'developer programmer software web website app computer technician it network data'],
        'media_marketing' => ['Writing, Media & Marketing', 'writer editor copywriter journalist marketer marketing social media publicist pr'],
        'legal' => ['Legal', 'lawyer solicitor barrister attorney legal law notary'],
        'finance' => ['Accounting, Tax & Finance', 'accountant accounting auditor audit tax bookkeeper finance financial insurance'],
        'health' => ['Health & Wellness', 'doctor nurse pharmacist dentist therapist counsellor counselor fitness trainer health medical'],
        'education' => ['Education, Tutoring & Training', 'teacher tutor lecturer trainer coach mentor training education lessons'],
        'construction' => ['Architecture, Building & Engineering', 'architect builder engineer contractor surveyor interior construction'],
        'property' => ['Real Estate', 'estate agent realtor property land surveyor valuer letting'],
        'transport_travel' => ['Transport, Travel & Logistics', 'driver transport travel tour logistics delivery shipping haulage car hire visa'],
        'consulting' => ['Business Consulting', 'consultant consulting adviser advisor strategy hr recruitment'],
        'home_services' => ['Home & Repair Services', 'electrician plumber painter carpenter cleaner cleaning repairs mechanic generator solar security'],
        'other' => ['Other', ''],
    ];

    /** @return array<int, string> */
    public static function keys(): array
    {
        return array_keys(self::ALL);
    }

    /** @return array<string, string> key => label */
    public static function labels(): array
    {
        return array_map(fn (array $category) => $category[0], self::ALL);
    }

    /** For dropdowns. */
    public static function options(): array
    {
        return array_map(fn (string $key, string $label) => compact('key', 'label'), self::keys(), array_values(self::labels()));
    }

    public static function searchWords(string $key): string
    {
        return isset(self::ALL[$key]) ? implode(' ', self::ALL[$key]) : '';
    }
}
