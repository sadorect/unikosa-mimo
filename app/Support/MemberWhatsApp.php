<?php

namespace App\Support;

use App\Models\Setting;
use App\Models\User;

/**
 * A wa.me link to a member's phone, for admins who need to reach them
 * directly. Most numbers are stored the way members typed them (080...), so
 * the country code is worked out from the number itself, then from the
 * member's chapter country, defaulting to Nigeria. Admins see the
 * international number before they open it.
 */
class MemberWhatsApp
{
    public const SETTING = 'admin_whatsapp_links';

    /** Dialling codes for the countries chapters are in. */
    private const CODES = [
        'nigeria' => '234', 'united kingdom' => '44', 'uk' => '44', 'england' => '44', 'scotland' => '44', 'wales' => '44',
        'united states' => '1', 'usa' => '1', 'us' => '1', 'canada' => '1', 'australia' => '61', 'ireland' => '353',
        'sweden' => '46', 'germany' => '49', 'south africa' => '27', 'ghana' => '233', 'netherlands' => '31',
    ];

    public static function enabled(): bool
    {
        return Setting::get(self::SETTING, 'true') !== 'false';
    }

    /** "2348101234567", or null when the number can't be made into a WhatsApp number with confidence. */
    public static function number(?string $phone, ?string $country = null): ?string
    {
        $raw = trim((string) $phone);
        $digits = preg_replace('/\D/', '', $raw);
        if ($digits === '' || strlen($digits) < 7) {
            return null;
        }

        if (str_starts_with($raw, '+')) {
            return self::plausible($digits);
        }
        if (str_starts_with($digits, '00')) {
            return self::plausible(substr($digits, 2));
        }

        $code = self::CODES[strtolower(trim((string) $country))] ?? '234';

        if (str_starts_with($digits, '0')) {
            $national = substr($digits, 1);
            // Nigerian mobiles (070/080/081/090/091, 11 digits) are by far the
            // most common here, also among members living abroad; 07... in the UK
            // collides with 070, so the chapter decides that one.
            if (strlen($digits) === 11 && preg_match('/^0(80|81|90|91)/', $digits)) {
                return '234'.$national;
            }
            if ($code === '1') {
                $code = '234'; // North American numbers never start with 0
            }

            return self::plausible($code.$national);
        }

        // Already international without the "+" (2348..., 4479..., 1617...).
        if (str_starts_with($digits, '234') && strlen($digits) === 13) {
            return $digits;
        }
        if (strlen($digits) === 10 && preg_match('/^[789][01]/', $digits) && $code === '234') {
            return '234'.$digits; // Nigerian mobile typed without the leading 0
        }
        if (strlen($digits) === 10 && $code === '1') {
            return '1'.$digits;
        }
        if (strlen($digits) >= 11) {
            return self::plausible($digits);
        }

        return null;
    }

    public static function link(User $user): ?string
    {
        $number = self::number($user->phone, $user->chapter?->country);

        return $number ? 'https://wa.me/'.$number : null;
    }

    /** "+234 810 123 4567"-ish, for showing which number the link opens. */
    public static function display(string $number): string
    {
        return '+'.$number;
    }

    private static function plausible(string $digits): ?string
    {
        return strlen($digits) >= 8 && strlen($digits) <= 15 ? $digits : null;
    }
}
