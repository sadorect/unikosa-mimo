<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\HasPermissionGuardedPage;
use App\Models\EmailJourneyLog;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\JourneyEmail;
use App\Notifications\MonthlyUpdateNotification;
use App\Support\EmailJourneys as Journeys;
use App\Support\MemberMail;
use App\Support\MonthlyUpdate;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;

/**
 * Switch the member email journeys and the monthly update on and off, pause
 * single steps, send yourself a test, and see the member funnel. Wording is
 * edited under Email Templates.
 */
class EmailJourneys extends Page implements HasForms
{
    use InteractsWithForms;
    use HasPermissionGuardedPage;

    protected static string|array $permission = 'manage settings';
    protected static ?string $navigationIcon = 'heroicon-o-envelope-open';
    protected static ?string $navigationGroup = 'Settings';
    protected static ?int $navigationSort = 48;
    protected static ?string $title = 'Email journeys';
    protected static ?string $slug = 'email-journeys';
    protected static string $view = 'filament.pages.email-journeys';

    public ?array $data = [];

    public function mount(): void
    {
        $values = [
            'email_journeys_enabled' => Setting::get('email_journeys_enabled') === '1',
            'monthly_update_enabled' => Setting::get('monthly_update_enabled') === '1',
            'test_step' => 'welcome.day3',
        ];
        foreach (array_keys(Journeys::STEPS) as $key) {
            $values[Journeys::stepSettingKey($key)] = Journeys::stepEnabled($key);
        }

        $this->form->fill($values);
    }

    public function form(Form $form): Form
    {
        $steps = [];
        foreach (Journeys::STEPS as $key => $def) {
            $steps[] = Forms\Components\Toggle::make(Journeys::stepSettingKey($key))->label($def['label']);
        }

        return $form->statePath('data')->schema([
            Forms\Components\Section::make('Switches')
                ->description('Both start off. Nothing is sent until you turn them on and save.')
                ->schema([
                    Forms\Components\Toggle::make('email_journeys_enabled')
                        ->label('Send the claim, welcome and come-back journeys')
                        ->helperText('Runs daily at 10:00 UTC. A member gets at most one journey email every '.Journeys::MIN_GAP_DAYS.' days.'),
                    Forms\Components\Toggle::make('monthly_update_enabled')
                        ->label('Send the monthly update')
                        ->helperText('First Tuesday of each month, 09:00 UTC. While on, it replaces the weekly blog and event digests.'),
                ]),
            Forms\Components\Section::make('Steps')
                ->description('Pause a single step here. Edit its wording under Settings › Email Templates (names start with "Journey:").')
                ->columns(2)
                ->schema($steps),
            Forms\Components\Section::make('Send yourself a test')
                ->schema([
                    Forms\Components\Select::make('test_step')
                        ->label('Email')
                        ->options(collect(Journeys::STEPS)->map(fn ($d) => $d['label'])->put('monthly', 'Monthly update')->all()),
                ]),
        ]);
    }

    public function save(): void
    {
        $state = $this->form->getState();

        Setting::set('email_journeys_enabled', $state['email_journeys_enabled'] ? '1' : '0', 'email');
        Setting::set('monthly_update_enabled', $state['monthly_update_enabled'] ? '1' : '0', 'email');
        foreach (array_keys(Journeys::STEPS) as $key) {
            $setting = Journeys::stepSettingKey($key);
            Setting::set($setting, ! empty($state[$setting]) ? '1' : '0', 'email');
        }

        activity('settings')->causedBy(Auth::user())->withProperties([
            'journeys' => $state['email_journeys_enabled'], 'monthly' => $state['monthly_update_enabled'],
        ])->log('Changed the email journey switches');

        Notification::make()->title('Saved')->success()->send();
    }

    /** The chosen email, to the admin's own address, with their own details filled in. */
    public function sendTest(): void
    {
        $user = Auth::user();
        $step = $this->data['test_step'] ?? 'welcome.day3';

        if ($step === 'monthly') {
            $update = new MonthlyUpdate;
            $content = $update->forMember($user, $update->shared());
            if ($content === null) {
                Notification::make()->title('Nothing to put in a monthly update right now, so none would be sent.')->warning()->send();

                return;
            }
            $user->notify(new MonthlyUpdateNotification($content));
        } else {
            $user->notify(new JourneyEmail($step));
        }

        Notification::make()->title('Test sent to '.$user->email)->success()->send();
    }

    /** @return array<int, array{label: string, value: string, note: string}> */
    public function funnel(): array
    {
        $approved = User::where('status', 'approved');
        $imported = (clone $approved)->where('imported', true)->count();
        $claimed = (clone $approved)->where('imported', true)->where('account_claimed', true)->count();
        $active = MemberMail::activeRecipients()->count();
        $complete = User::where('status', 'approved')->where(fn ($q) => $q->where('imported', false)->orWhere('account_claimed', true))
            ->whereNotNull('avatar')->whereNotNull('profession')->whereNotNull('city')->count();
        $all = (clone $approved)->count();
        $seen = (clone $approved)->where('last_seen_at', '>=', now()->subDays(30))->count();
        $invited = User::whereNotNull('invited_by_id')->where('created_at', '>=', now()->subDays(90))->count();
        $pct = fn ($a, $b) => $b ? round($a / $b * 100).'%' : '–';

        return [
            ['label' => 'Imported members who claimed', 'value' => $pct($claimed, $imported), 'note' => "{$claimed} of {$imported} · target 30%"],
            ['label' => 'Members with photo, profession and city', 'value' => $pct($complete, $active + 0), 'note' => "{$complete} of members who can sign in · target 50%"],
            ['label' => 'Seen in the last 30 days', 'value' => $pct($seen, $all), 'note' => "{$seen} of {$all} · target 35%"],
            ['label' => 'Joined through a classmate, last 90 days', 'value' => (string) $invited, 'note' => 'sign-ups and claims via an invite link'],
            ['label' => 'Stopped all email', 'value' => (string) User::whereNotNull('email_opt_out_at')->count(), 'note' => 'unsubscribed or marked as spam'],
            ['label' => 'Addresses that bounced', 'value' => (string) User::whereNotNull('email_bounced_at')->count(), 'note' => 'cleared when the member changes their address'],
        ];
    }

    /** @return array<int, array{label: string, sent: int, clicked: int}> */
    public function stepStats(): array
    {
        $rows = EmailJourneyLog::query()
            ->where('sent_at', '>=', now()->subDays(30))
            ->selectRaw('journey, step, count(*) as sent, count(clicked_at) as clicked')
            ->groupBy('journey', 'step')->get();

        return $rows->map(fn ($r) => [
            'label' => Journeys::STEPS[$r->journey.'.'.$r->step]['label'] ?? ($r->journey === 'monthly' ? 'Monthly update '.$r->step : $r->journey.' '.$r->step),
            'sent' => (int) $r->sent,
            'clicked' => (int) $r->clicked,
        ])->sortBy('label')->values()->all();
    }
}
