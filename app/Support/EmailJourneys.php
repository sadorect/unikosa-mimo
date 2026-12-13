<?php

namespace App\Support;

use App\Models\EmailJourneyLog;
use App\Models\EmailTemplate;
use App\Models\Event;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * The claim, welcome and come-back journeys: when each step is due, when it
 * is skipped, what it says and where its button goes.
 *
 * Claim and welcome steps go out only inside a short window after their day,
 * so turning the journeys on never sends a backlog of old steps at once.
 */
class EmailJourneys
{
    public const STEPS = [
        'claim.day5' => ['journey' => 'claim', 'step' => 'day5', 'day' => 5, 'category' => 'claim', 'button' => 'Claim my profile', 'label' => 'Claim reminder (day 5)'],
        'claim.day21' => ['journey' => 'claim', 'step' => 'day21', 'day' => 21, 'category' => 'claim', 'button' => 'Claim my profile', 'label' => 'Claim, last reminder (day 21)'],
        'welcome.day0' => ['journey' => 'welcome', 'step' => 'day0', 'day' => 0, 'category' => 'tips', 'button' => 'Open my dashboard', 'label' => 'Welcome after claiming (day 0)'],
        'welcome.day3' => ['journey' => 'welcome', 'step' => 'day3', 'day' => 3, 'category' => 'tips', 'button' => 'Complete my profile', 'label' => 'Complete your profile (day 3)'],
        'welcome.day8' => ['journey' => 'welcome', 'step' => 'day8', 'day' => 8, 'category' => 'tips', 'button' => 'See my set', 'label' => 'Your set (day 8)'],
        'welcome.day15' => ['journey' => 'welcome', 'step' => 'day15', 'day' => 15, 'category' => 'tips', 'button' => 'List my business', 'label' => 'Business and services (day 15)'],
        'welcome.day28' => ['journey' => 'welcome', 'step' => 'day28', 'day' => 28, 'category' => 'invite_asks', 'button' => 'Invite a classmate', 'label' => 'Invite a classmate (day 28)'],
        'comeback.day60' => ['journey' => 'comeback', 'step' => 'day60', 'day' => 60, 'category' => 'tips', 'button' => 'See what is new', 'label' => 'Come back (60 days quiet)'],
        'comeback.day120' => ['journey' => 'comeback', 'step' => 'day120', 'day' => 120, 'category' => 'tips', 'button' => 'Choose what I receive', 'label' => 'Keep writing? (120 days quiet)'],
    ];

    /** A claim or welcome step may still go out this many days after its day. */
    public const WINDOW_DAYS = 6;

    /** No member gets two journey emails less than this many days apart. */
    public const MIN_GAP_DAYS = 3;

    /** Welcome steps one in ten members do not get while the comparison runs. */
    public const HOLDOUT_STEPS = ['welcome.day3', 'welcome.day8', 'welcome.day15', 'welcome.day28'];

    public static function enabled(): bool
    {
        return Setting::get('email_journeys_enabled') === '1';
    }

    public static function stepSettingKey(string $key): string
    {
        return 'email_step_'.str_replace('.', '_', $key);
    }

    public static function stepEnabled(string $key): bool
    {
        return Setting::get(static::stepSettingKey($key), '1') === '1';
    }

    public static function templateKey(string $key): string
    {
        return 'journey_'.str_replace('.', '_', $key);
    }

    public static function joinedAt(User $user): ?Carbon
    {
        return $user->claimed_at ?? $user->reviewed_at ?? $user->created_at;
    }

    /** The date a journey counts from for this member, or null if they are not in it. */
    public static function anchorFor(User $user, string $journey): ?Carbon
    {
        return match ($journey) {
            'claim' => $user->status === 'approved' && $user->imported && ! $user->account_claimed ? $user->claim_invited_at : null,
            'welcome' => MemberMail::isActiveAccount($user) ? static::joinedAt($user) : null,
            // Only once the welcome series is well over, counted from the last visit.
            'comeback' => MemberMail::isActiveAccount($user) && static::joinedAt($user)?->lt(now()->subDays(45))
                ? ($user->last_seen_at ?? static::joinedAt($user))
                : null,
            default => null,
        };
    }

    /** The anchor this step is due for today, or null when it is not due. */
    public static function dueAnchor(User $user, string $key, ?Carbon $today = null): ?Carbon
    {
        $def = static::STEPS[$key];
        $today = ($today ?? now())->copy()->startOfDay();
        $anchor = static::anchorFor($user, $def['journey'])?->copy()->startOfDay();

        if ($anchor === null || $anchor->gt($today)) {
            return null;
        }

        $days = (int) $anchor->diffInDays($today);

        if ($def['journey'] === 'comeback') {
            if ($days < $def['day']) {
                return null;
            }
            // The second come-back email only follows the first, a month later.
            if ($key === 'comeback.day120' && ! EmailJourneyLog::where('user_id', $user->id)
                ->where('journey', 'comeback')->where('step', 'day60')
                ->whereDate('anchor', $anchor)->where('sent_at', '<=', now()->subDays(30))->exists()) {
                return null;
            }
        } elseif ($days < $def['day'] || $days > $def['day'] + static::WINDOW_DAYS) {
            return null;
        }

        // Members who signed up themselves already got the approval email.
        if ($key === 'welcome.day0' && ! $user->imported) {
            return null;
        }

        if (static::alreadyDone($user, $key) || static::inHoldout($user, $key)) {
            return null;
        }

        return $anchor;
    }

    /** The member already did what this step asks, so it would only be noise. */
    public static function alreadyDone(User $user, string $key): bool
    {
        return match ($key) {
            'welcome.day3' => filled($user->avatar) && filled($user->profession) && filled($user->city),
            'welcome.day15' => $user->businessListings()->exists() || (bool) $user->serviceListing?->isLive(),
            'welcome.day28' => User::where('invited_by_id', $user->id)->exists(),
            default => false,
        };
    }

    /**
     * One member in ten who joined while the comparison runs skips the welcome
     * tips, so their activity shows whether the tips make a difference.
     */
    public static function inHoldout(User $user, string $key): bool
    {
        $until = Setting::get('email_holdout_until');

        return in_array($key, static::HOLDOUT_STEPS, true)
            && $until
            && $user->id % 10 === 0
            && static::joinedAt($user)?->lte(Carbon::parse($until)->endOfDay());
    }

    /** Where the button goes: a path on this site. */
    public static function targetPath(User $user, string $key): string
    {
        return match ($key) {
            'claim.day5', 'claim.day21' => '/claim-profile',
            'welcome.day3' => '/profile',
            'welcome.day8' => $user->graduating_set_id ? '/sets/'.$user->graduating_set_id : '/sets',
            'welcome.day15' => '/business/create',
            'welcome.day28' => '/dashboard#invite',
            'comeback.day120' => '/profile#email-settings',
            default => '/dashboard',
        };
    }

    /** @return array{joined: int, total: int} approved members of a set, and how many of them can sign in. */
    public static function setProgress(?int $setId): array
    {
        if (! $setId) {
            return ['joined' => 0, 'total' => 0];
        }

        $base = User::where('graduating_set_id', $setId)->where('status', 'approved');

        return [
            'total' => (clone $base)->count(),
            'joined' => (clone $base)->where(fn ($q) => $q->where('imported', false)->orWhere('account_claimed', true))->count(),
        ];
    }

    public static function variables(User $user, ?Carbon $anchor = null): array
    {
        $progress = static::setProgress($user->graduating_set_id);
        $others = max(0, $progress['joined'] - (MemberMail::isActiveAccount($user) ? 1 : 0));
        $since = $anchor ?? now()->subDays(60);

        return [
            'name' => $user->name,
            'first_name' => strtok((string) $user->name, ' ') ?: $user->name,
            'set_name' => $user->graduatingSet?->name ?? 'your',
            'set_joined' => $progress['joined'],
            'set_total' => $progress['total'],
            'set_line' => $others > 0
                ? $others.' of your set mates '.($others === 1 ? 'is' : 'are').' already on the platform.'
                : 'Be the first of your set to join.',
            'invite_url' => route('invite.join', ['code' => $user->ensureInviteCode()]),
            'new_members' => User::where('status', 'approved')->where('created_at', '>=', $since)->count(),
            'upcoming_events' => Event::where('status', 'approved')->where('start_at', '>=', now())->count(),
        ];
    }

    /**
     * The step's wording as admins left it, or the built-in text if its
     * template was deleted.
     *
     * @return array{subject: string, lines: string[]}
     */
    public static function render(string $templateKey, array $variables): array
    {
        $rendered = EmailTemplate::render($templateKey, $variables);

        if ($rendered === null) {
            $default = collect(static::templates())->firstWhere('key', $templateKey);
            $variables = array_merge(['site_name' => Setting::get('site_name', 'UNIKOSA')], $variables);
            $rendered = [
                'subject' => EmailTemplate::substitute($default['subject'] ?? '', $variables),
                'body' => EmailTemplate::substitute($default['body'] ?? '', $variables),
            ];
        }

        return [
            'subject' => $rendered['subject'],
            'lines' => array_values(array_filter(preg_split('/\r\n|\r|\n/', $rendered['body']), fn ($l) => trim($l) !== '')),
        ];
    }

    /**
     * Puts template lines into a mail. A first line that greets ("Hello Ada,")
     * becomes the greeting, so Laravel's default "Hello!" does not appear above it.
     */
    public static function fill(\Illuminate\Notifications\Messages\MailMessage $mail, array $lines, string $name): \Illuminate\Notifications\Messages\MailMessage
    {
        if ($lines && preg_match('/^(hello|hi|dear|welcome)\b.{0,80}[,!]$/i', trim($lines[0]))) {
            $mail->greeting(trim(array_shift($lines)));
        } else {
            $mail->greeting('Hello '.(strtok($name, ' ') ?: $name).',');
        }

        foreach ($lines as $line) {
            $mail->line($line);
        }

        return $mail;
    }

    /** The editable wording, added to email_templates by migration. */
    public static function templates(): array
    {
        $vars = ['site_name', 'name', 'first_name', 'set_name', 'set_joined', 'set_total', 'set_line', 'invite_url'];

        return [
            ['key' => 'journey_claim_day5', 'name' => 'Journey: claim reminder (day 5)', 'variables' => $vars,
                'subject' => 'Your {{ set_name }} set mates are gathering on {{ site_name }}',
                'body' => "Hello {{ name }},\nYou filled in the alumni registration form, so we saved a profile for you in the {{ set_name }} set. {{ set_line }}\nClaiming takes two minutes: find your email address on the claim page, enter the 6-digit code we send you, and choose a password."],
            ['key' => 'journey_claim_day21', 'name' => 'Journey: last claim reminder (day 21)', 'variables' => $vars,
                'subject' => 'Last reminder: your {{ site_name }} profile is still unclaimed',
                'body' => "Hello {{ name }},\nThis is our last reminder. Your profile in the {{ set_name }} set is still waiting for you. {{ set_line }}\nIf you would rather not join, there is nothing to do: we will not email you about it again."],
            ['key' => 'journey_welcome_day0', 'name' => 'Journey: welcome after claiming (day 0)', 'variables' => $vars,
                'subject' => 'Welcome to {{ site_name }}, {{ first_name }}',
                'body' => "Thank you for claiming your profile. Here is what you can do now:\n• Find classmates in the directory and on your set page\n• See upcoming events near you\n• Find or post jobs, and list your business\nOver the next few weeks we will send you a few short tips. You can change what you receive at any time."],
            ['key' => 'journey_welcome_day3', 'name' => 'Journey: complete your profile (day 3)', 'variables' => $vars,
                'subject' => 'Help your classmates recognise you',
                'body' => "Hello {{ first_name }},\nYour set mates search by name, city and profession. A photo and two details help them find you.\nYou control what others see: your email and phone stay hidden unless you switch them on."],
            ['key' => 'journey_welcome_day8', 'name' => 'Journey: your set (day 8)', 'variables' => $vars,
                'subject' => 'Who from the {{ set_name }} set is already here?',
                'body' => "Hello {{ first_name }},\n{{ set_joined }} of the {{ set_total }} members of the {{ set_name }} set have joined so far. Your set page lists everyone, and you can message any of them directly.\nIf someone has not joined yet, you can ask us to remind them from the same page."],
            ['key' => 'journey_welcome_day15', 'name' => 'Journey: business and services (day 15)', 'variables' => $vars,
                'subject' => 'Put your work in front of fellow alumni',
                'body' => "Hello {{ first_name }},\nAlumni prefer to buy from and hire people they know. List your business in the Business Directory, or mark yourself available for hire on your profile, and members can find you by what you do."],
            ['key' => 'journey_welcome_day28', 'name' => 'Journey: invite a classmate (day 28)', 'variables' => $vars,
                'subject' => 'Your set is not complete without them',
                'body' => "Hello {{ first_name }},\n{{ set_joined }} members of the {{ set_name }} set are on {{ site_name }}. Think of one person you sat beside in class and send them your personal link:\n{{ invite_url }}\nYour dashboard has a button to share it on WhatsApp."],
            ['key' => 'journey_comeback_day60', 'name' => 'Journey: come back (60 days quiet)', 'variables' => array_merge($vars, ['new_members', 'upcoming_events']),
                'subject' => 'Here is what you missed on {{ site_name }}',
                'body' => "Hello {{ first_name }},\nIt has been a while. Since your last visit {{ new_members }} members have joined, and {{ upcoming_events }} events are coming up.\nYour classmates are one click away."],
            ['key' => 'journey_comeback_day120', 'name' => 'Journey: keep writing? (120 days quiet)', 'variables' => $vars,
                'subject' => 'Should we keep writing to you?',
                'body' => "Hello {{ first_name }},\nWe have not seen you on {{ site_name }} for a few months. If our emails are not useful, choose fewer or none on your email settings page and we will respect it.\nIf you would like to stay in touch, there is nothing to do."],
            ['key' => 'monthly_update', 'name' => 'Monthly update: subject and opening', 'variables' => ['site_name', 'first_name', 'month', 'set_name'],
                'subject' => '{{ month }} on {{ site_name }}: your set and the wider network',
                'body' => "Hello {{ first_name }},\nHere is what happened across the alumni network this month."],
            ['key' => 'claim_peer_reminder', 'name' => 'Classmate asked us to remind you to claim', 'variables' => ['site_name', 'name', 'set_name', 'inviter_name'],
                'subject' => '{{ inviter_name }} asked us to remind you about {{ site_name }}',
                'body' => "Hello {{ name }},\nYour classmate {{ inviter_name }} from the {{ set_name }} set is on {{ site_name }} and would like you to join them.\nWe saved a profile for you from the alumni registration form. Claiming takes two minutes: find your email address on the claim page, enter the 6-digit code we send you, and choose a password."],
        ];
    }
}
