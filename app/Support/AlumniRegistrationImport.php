<?php

namespace App\Support;

use App\Models\Chapter;
use App\Models\Set;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Turns the alumni registration form export (Google Forms → xlsx) into
 * imported, approved, unclaimed members that can later claim their profile.
 *
 * plan() only reads; commit() writes everything in one transaction and skips
 * any email already on the platform, so running it twice adds nothing.
 */
class AlumniRegistrationImport
{
    public const SOURCE = 'alumni-registration-form';

    /** Header fragments (lower case) → our field names. First match wins. */
    private const COLUMNS = [
        'timestamp' => 'timestamp',
        'email address' => 'email',
        'full name' => 'name',
        'gender' => 'gender',
        'phone number' => 'phone',
        'school name' => 'school',
        'year of entry' => 'year_of_entry',
        'year of graduation' => 'year_of_graduation',
        'set name' => 'set_name',
        'set whatsapp group' => 'in_set_whatsapp_group',
        'set representative' => 'set_representative',
        'state of residence' => 'residence',
        'city/area' => 'city',
        'alumni chapter' => 'chapter',
        'alumni whatsapp community' => 'whatsapp_community_consent',
        'whatsapp channel' => 'whatsapp_channel_consent',
        'engage with the alumni' => 'engagement_interests',
        'consent' => 'consent',
        'hall of residence' => 'hall',
    ];

    /** Places outside Nigeria, matched as whole words in residence then city. */
    private const COUNTRIES = [
        'United Kingdom' => ['united kingdom', 'uk', 'england', 'scotland', 'wales', 'london'],
        'United States' => ['united states', 'unites states', 'usa', 'us', 'america', 'california', 'texas', 'georgia', 'indiana', 'pennsylvania', 'rhode island'],
        'Canada' => ['canada', 'ontario', 'toronto', 'vancouver'],
        'Australia' => ['australia', 'new south wales', 'sydney', 'adelaide'],
        'Ireland' => ['ireland', 'cork', 'dublin'],
        'Germany' => ['germany', 'nrw'],
        'Sweden' => ['sweden'],
        'South Africa' => ['south africa'],
    ];

    /** Nigerian states and the towns members wrote, matched as whole words. */
    private const STATES = [
        'Lagos' => ['lagos', 'lagis', 'ikeja', 'ikorodu', 'lekki', 'ajah', 'alimosho', 'ipaja', 'ikotun', 'egbeda', 'festac', 'amuwo odofin', 'agege', 'ogudu', 'meiran', 'abule egba', 'abule-egba', 'magodo', 'ojodu', 'ojota', 'somolu', 'ogba', 'yaba', 'idi araba', 'victoria island', 'kosofe', 'beger'],
        'Ogun' => ['ogun', 'ota', 'sango', 'mowe', 'akute', 'agbado', 'abeokuta', 'ewekoro', 'redemption city'],
        'Ekiti' => ['ekiti', 'ado', 'ikere', 'ido', 'iyin', 'ijero', 'ikole'],
        'Ondo' => ['ondo', 'akure', 'akuew', 'owo'],
        'Oyo' => ['oyo', 'ibadan', 'ogbomoso', 'eleyele'],
        'Osun' => ['osun', 'osogbo', 'ile ife', 'ife', 'ilesa'],
        'FCT' => ['abuja', 'fct', 'federal capital territory', 'karu', 'lugbe', 'kubwa', 'wuse', 'garki'],
        'Kogi' => ['kogi', 'okene', 'adavi'],
        'Rivers' => ['rivers', 'port harcourt'],
        'Gombe' => ['gombe'],
    ];

    private const HOUSES = [
        'afolabi' => 'Afolabi Ajayi',
        'ogoga' => 'Ogoga',
        'ogaga' => 'Ogoga',
        'fabunmi' => 'Fabunmi',
        'fabumi' => 'Fabunmi',
        'babalola' => 'Babalola',
    ];

    /** @var array<int, array<string, mixed>> */
    public array $people = [];

    /** @var array<int, array{row:int, email:string, reason:string}> */
    public array $skipped = [];

    public int $responses = 0;

    public function __construct(private string $path) {}

    /** Read the sheet and work out, without writing anything, what would be created. */
    public function plan(): static
    {
        $rows = IOFactory::load($this->path)->getSheet(0)->toArray(null, true, true, false);
        $map = $this->mapHeaders(array_shift($rows) ?? []);

        foreach (['email', 'name'] as $required) {
            if (! in_array($required, $map, true)) {
                throw new \RuntimeException("The sheet has no \"{$required}\" column.");
            }
        }

        $byEmail = [];
        foreach ($rows as $i => $row) {
            $values = [];
            foreach ($map as $index => $field) {
                $values[$field] = trim(preg_replace('/\s+/u', ' ', (string) ($row[$index] ?? '')));
            }
            if (implode('', $values) === '') {
                continue;
            }
            $this->responses++;
            $values['row'] = $i + 2;
            $values['email'] = mb_strtolower($values['email']);

            if (! filter_var($values['email'], FILTER_VALIDATE_EMAIL)) {
                $this->skipped[] = ['row' => $values['row'], 'email' => $values['email'], 'reason' => 'no valid email'];
                continue;
            }
            $byEmail[$values['email']][] = $values;
        }

        $existing = User::withTrashed()
            ->whereIn(DB::raw('LOWER(email)'), array_keys($byEmail))
            ->pluck('email')->map(fn ($e) => mb_strtolower($e))->flip();

        $sets = Set::pluck('id', 'year');

        foreach ($byEmail as $email => $submissions) {
            $latest = $this->pickSubmission($submissions);

            if ($existing->has($email)) {
                $this->skipped[] = ['row' => $latest['row'], 'email' => $email, 'reason' => 'already on the platform'];
                continue;
            }

            $this->people[] = $this->person($latest, count($submissions), $sets);
        }

        return $this;
    }

    /**
     * Write the plan. Creates missing chapters, then the members, all or nothing.
     *
     * @return array{members:int, chapters:array<int,string>}
     */
    public function commit(): array
    {
        $createdChapters = [];

        DB::transaction(function () use (&$createdChapters) {
            $chapters = [];
            foreach ($this->people as $person) {
                $key = $person['chapter_key'];
                if ($key === null || isset($chapters[$key])) {
                    continue;
                }
                [$chapter, $created] = $this->findOrCreateChapter($person);
                $chapters[$key] = $chapter->id;
                if ($created) {
                    $createdChapters[] = $chapter->name;
                }
            }

            $now = now();
            foreach ($this->people as $person) {
                // Re-checked inside the transaction: someone may have signed up since plan().
                if (User::withTrashed()->whereRaw('LOWER(email) = ?', [$person['email']])->exists()) {
                    continue;
                }

                $user = new User([
                    'name' => $person['name'],
                    'email' => $person['email'],
                    'phone' => $person['phone'],
                    'gender' => $person['gender'],
                    'graduating_set_id' => $person['graduating_set_id'],
                    'house' => $person['house'],
                    'country' => $person['country'],
                    'city' => $person['city'],
                    'chapter_id' => $person['chapter_key'] ? $chapters[$person['chapter_key']] : null,
                    'status' => 'approved',
                    'imported' => true,
                    'account_claimed' => false,
                    'imported_at' => $now,
                    'password' => null,
                ]);
                $user->forceFill(['import_meta' => $person['meta']]);
                $user->save();
            }
        });

        return ['members' => count($this->people), 'chapters' => $createdChapters];
    }

    /** One line per person and per skipped row, for a human to check. */
    public function writeReport(string $file): void
    {
        $handle = fopen($file, 'w');
        fputcsv($handle, ['sheet row', 'outcome', 'email', 'name', 'gender', 'phone', 'graduating set year', 'set name given', 'house', 'country', 'city', 'chapter', 'chapter given', 'times submitted', 'needs a look']);

        foreach ($this->people as $p) {
            fputcsv($handle, [
                $p['meta']['sheet_row'], 'create', $p['email'], $p['name'], $p['gender'], $p['phone'],
                $p['set_year'] ?? '', $p['meta']['set_name_given'], $p['house'], $p['country'] ?? '', $p['city'],
                $p['chapter_name'] ?? '', $p['meta']['chapter_given'], $p['meta']['times_submitted'], implode('; ', $p['flags']),
            ]);
        }
        foreach ($this->skipped as $s) {
            fputcsv($handle, [$s['row'], 'skip: ' . $s['reason'], $s['email']]);
        }

        fclose($handle);
    }

    /** @return array<string, int> chapter name → members */
    public function chapterCounts(): array
    {
        $counts = [];
        foreach ($this->people as $p) {
            $name = $p['chapter_name'] ?? '(none)';
            $counts[$name] = ($counts[$name] ?? 0) + 1;
        }
        arsort($counts);

        return $counts;
    }

    // ------------------------------------------------------------------

    private function mapHeaders(array $headers): array
    {
        $map = [];
        foreach ($headers as $index => $header) {
            $h = mb_strtolower(trim((string) $header));
            if ($h === '') {
                continue;
            }
            foreach (self::COLUMNS as $fragment => $field) {
                if (str_contains($h, $fragment) && ! in_array($field, $map, true)) {
                    $map[$index] = $field;
                    break;
                }
            }
        }

        return $map;
    }

    /** The newest submission, unless its name is plainly not a name (one row has the school's). */
    private function pickSubmission(array $submissions): array
    {
        usort($submissions, fn ($a, $b) => $this->submittedAt($b) <=> $this->submittedAt($a));

        foreach ($submissions as $s) {
            if (! preg_match('/\b(school|college)\b/i', $s['name']) && $s['name'] !== '') {
                return $s;
            }
        }

        return $submissions[0];
    }

    private function submittedAt(array $s): int
    {
        try {
            return Carbon::createFromFormat('n/j/Y H:i:s', $s['timestamp'] ?? '', 'Africa/Lagos')->timestamp;
        } catch (\Throwable) {
            return 0;
        }
    }

    private function person(array $s, int $times, $sets): array
    {
        $flags = [];

        $year = $this->graduationYear($s['year_of_graduation'] ?? '');
        $setId = $year ? ($sets[$year] ?? null) : null;
        if (! $setId) {
            $flags[] = 'no set for graduation year "' . ($s['year_of_graduation'] ?? '') . '"';
        }
        // A set name that differs from the graduation year is normal (entry set vs
        // actual year, repeated years): members choose their set when they claim.

        [$country, $state] = $this->place($s['residence'] ?? '', $s['city'] ?? '');
        if (! $country) {
            $flags[] = 'could not tell the country';
        } elseif ($country === 'Nigeria' && ! $state) {
            $flags[] = 'could not tell the Nigerian state';
        }

        if ($country === 'Nigeria') {
            $chapterKey = $state ? 'NG:' . $state : null;
            $chapterName = $state ? ($state === 'FCT' ? 'Abuja (FCT) Chapter' : "{$state} Chapter") : null;
        } else {
            $chapterKey = $country ? 'C:' . $country : null;
            $chapterName = $country ? $this->countryChapterName($country) : null;
        }

        $house = $this->house($s['hall'] ?? '');
        if (($s['hall'] ?? '') !== '' && ! $house) {
            $flags[] = 'unknown house "' . $s['hall'] . '"';
        }
        if ($times > 1) {
            $flags[] = "submitted {$times} times, newest kept";
        }

        $gender = mb_strtolower($s['gender'] ?? '');

        return [
            'email' => $s['email'],
            'name' => $this->tidyName($s['name']),
            'phone' => ($s['phone'] ?? '') ?: null,
            'gender' => in_array($gender, ['male', 'female'], true) ? $gender : null,
            'graduating_set_id' => $setId,
            'set_year' => $setId ? $year : null,
            'house' => $house,
            'country' => $country,
            'city' => ($s['city'] ?? '') !== '' ? $this->tidyName($s['city']) : null,
            'chapter_key' => $chapterKey,
            'chapter_name' => $chapterName,
            'state' => $state,
            'flags' => $flags,
            'meta' => [
                'source' => self::SOURCE,
                'file' => basename($this->path),
                'sheet_row' => $s['row'],
                'submitted_at' => $s['timestamp'] ?? null,
                'times_submitted' => $times,
                'name_given' => $s['name'],
                'school_attended' => $s['school'] ?? null,
                'year_of_entry' => $s['year_of_entry'] ?? null,
                'year_of_graduation' => $s['year_of_graduation'] ?? null,
                'set_name_given' => $s['set_name'] ?? null,
                'in_set_whatsapp_group' => $s['in_set_whatsapp_group'] ?? null,
                'set_representative_given' => $s['set_representative'] ?? null,
                'residence_given' => $s['residence'] ?? null,
                'city_given' => $s['city'] ?? null,
                'chapter_given' => $s['chapter'] ?? null,
                'nigerian_state' => $state,
                'hall_given' => $s['hall'] ?? null,
                'whatsapp_community_consent' => $s['whatsapp_community_consent'] ?? null,
                'whatsapp_channel_consent' => $s['whatsapp_channel_consent'] ?? null,
                'engagement_interests' => array_values(array_filter(array_map('trim', explode(',', $s['engagement_interests'] ?? '')))),
                'consent' => $s['consent'] ?? null,
            ],
        ];
    }

    private function graduationYear(string $text): ?int
    {
        if (preg_match('/\b((?:19|20)\d\d)/', $text, $m)) {
            return (int) $m[1];
        }
        // "92", "Class of 96", "Unique 92": two digits on their own.
        if (preg_match('/(?<!\d)(\d\d)(?!\d)/', $text, $m)) {
            $yy = (int) $m[1];

            return $yy > 50 ? 1900 + $yy : 2000 + $yy;
        }

        return null;
    }

    /** @return array{0:?string, 1:?string} country, Nigerian state */
    private function place(string $residence, string $city): array
    {
        $residence = $this->plain($residence);
        $city = $this->plain($city);

        foreach ([$residence, $city] as $text) {
            if (($country = $this->firstMatch($text, self::COUNTRIES)) !== null) {
                return [$country, null];
            }
        }

        // City first: "Lagos/Nigeria, Ota" lives in Ogun. Earliest town named wins.
        foreach ([$city, $residence] as $text) {
            if (($state = $this->firstMatch($text, self::STATES)) !== null) {
                return ['Nigeria', $state];
            }
        }

        return [preg_match('/\bnigeria/', $residence . ' ' . $city) ? 'Nigeria' : null, null];
    }

    /** The key whose word appears earliest in the text. */
    private function firstMatch(string $text, array $table): ?string
    {
        $best = null;
        $bestAt = PHP_INT_MAX;
        foreach ($table as $key => $words) {
            foreach ($words as $word) {
                if (preg_match('/(?<![a-z])' . preg_quote($word, '/') . '(?![a-z])/', $text, $m, PREG_OFFSET_CAPTURE)
                    && $m[0][1] < $bestAt) {
                    $best = $key;
                    $bestAt = $m[0][1];
                }
            }
        }

        return $best;
    }

    private function house(string $hall): ?string
    {
        $text = $this->plain($hall);
        $best = null;
        $bestAt = PHP_INT_MAX;
        foreach (self::HOUSES as $word => $house) {
            $at = strpos($text, $word);
            if ($at !== false && $at < $bestAt) {
                $best = $house;
                $bestAt = $at;
            }
        }

        return $best;
    }

    private function plain(string $text): string
    {
        return mb_strtolower(Str::ascii($text));
    }

    /** "OKONJO, TEMITOPE" → "Okonjo, Temitope"; mixed case is left as the member wrote it. */
    private function tidyName(string $name): string
    {
        $name = trim($name, " \t,");
        if ($name === mb_strtoupper($name) || $name === mb_strtolower($name)) {
            $name = mb_convert_case(mb_strtolower($name), MB_CASE_TITLE);
        }

        return $name;
    }

    private function countryChapterName(string $country): string
    {
        $existing = Chapter::where('country', $country)->orderBy('id')->value('name');

        return $existing ?? "{$country} Chapter";
    }

    /** @return array{0: Chapter, 1: bool} */
    private function findOrCreateChapter(array $person): array
    {
        if (str_starts_with($person['chapter_key'], 'C:')) {
            $country = $person['country'];
            if ($chapter = Chapter::where('country', $country)->orderBy('id')->first()) {
                return [$chapter, false];
            }

            return [Chapter::create(['name' => "{$country} Chapter", 'country' => $country]), true];
        }

        $state = $person['state'];
        $name = $person['chapter_name'];
        if ($chapter = Chapter::where('country', 'Nigeria')->where('name', $name)->first()) {
            return [$chapter, false];
        }

        return [Chapter::create([
            'name' => $name,
            'country' => 'Nigeria',
            'city' => $state === 'FCT' ? 'Abuja' : $state,
        ]), true];
    }
}
