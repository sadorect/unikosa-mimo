<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\HasPermissionGuardedPage;
use App\Models\DuesRate;
use App\Models\Setting;
use App\Services\DuesLedger;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * The annual-dues rules (yearly rates and the registration fee) and the bank
 * details members are shown. Saving re-works every member's charges.
 */
class DuesSettings extends Page implements HasForms
{
    use InteractsWithForms;
    use HasPermissionGuardedPage;

    protected static string|array $permission = 'manage dues';
    protected static ?string $navigationIcon = 'heroicon-o-cog-6-tooth';
    protected static ?string $navigationGroup = 'Finance';
    protected static ?int $navigationSort = 22;
    protected static ?string $title = 'Dues settings';
    protected static ?string $slug = 'dues-settings';
    protected static string $view = 'filament.pages.site-settings';

    private const TEXT = ['dues_bank_name', 'dues_account_number', 'dues_account_name', 'dues_contact_email'];

    public ?array $data = [];

    public function mount(): void
    {
        $values = [
            'rates' => DuesRate::orderBy('from_year')->get()->map(fn ($r) => ['from_year' => $r->from_year, 'annual' => $r->annual_amount / 100])->all(),
            'registration_fee' => ((int) Setting::get('dues_registration_fee', 200000)) / 100,
        ];
        foreach (self::TEXT as $key) {
            $values[$key] = Setting::get($key);
        }
        $this->form->fill($values);
    }

    public function form(Form $form): Form
    {
        return $form->statePath('data')->schema([
            Forms\Components\Section::make('Rates')
                ->description('A member is charged the registration fee once, then the yearly due for every year from the year after their set graduated, at the rate in force that year. Changing these re-works everyone\'s charges.')
                ->schema([
                    Forms\Components\TextInput::make('registration_fee')->label('Registration and ID card (₦)')->numeric()->minValue(0)->required(),
                    Forms\Components\Repeater::make('rates')
                        ->label('Yearly due')
                        ->schema([
                            Forms\Components\TextInput::make('from_year')->label('From year')->numeric()->minValue(1900)->maxValue(2100)->required(),
                            Forms\Components\TextInput::make('annual')->label('Per year (₦)')->numeric()->minValue(0)->required(),
                        ])
                        ->columns(2)
                        ->minItems(1)
                        ->reorderable(false)
                        ->helperText('The earliest row applies to every year before the next row.'),
                ]),
            Forms\Components\Section::make('How members pay')
                ->description('Shown on every member\'s My Dues page.')
                ->columns(2)
                ->schema([
                    Forms\Components\TextInput::make('dues_bank_name')->label('Bank')->maxLength(100),
                    Forms\Components\TextInput::make('dues_account_number')->label('Account number')->maxLength(30),
                    Forms\Components\TextInput::make('dues_account_name')->label('Account name')->maxLength(150)->columnSpanFull(),
                    Forms\Components\TextInput::make('dues_contact_email')->label('Send payment references to')->email()->maxLength(150),
                ]),
        ]);
    }

    public function save(): void
    {
        abort_unless(Auth::user()?->can('manage dues'), 403);
        $data = $this->form->getState();

        $years = array_map(fn ($r) => (int) $r['from_year'], $data['rates']);
        if (count($years) !== count(array_unique($years))) {
            Notification::make()->title('Each rate needs a different "from year".')->danger()->send();

            return;
        }

        $before = [
            'registration_fee' => Setting::get('dues_registration_fee'),
            'rates' => DuesRate::orderBy('from_year')->pluck('annual_amount', 'from_year')->all(),
        ];

        DB::transaction(function () use ($data) {
            DuesRate::query()->delete();
            foreach ($data['rates'] as $rate) {
                DuesRate::create(['from_year' => (int) $rate['from_year'], 'annual_amount' => (int) round(((float) $rate['annual']) * 100)]);
            }
            Setting::set('dues_registration_fee', (string) (int) round(((float) $data['registration_fee']) * 100), 'dues');
            foreach (self::TEXT as $key) {
                Setting::set($key, (string) ($data[$key] ?? ''), 'dues');
            }
        });

        activity('dues')->causedBy(Auth::user())
            ->withProperties(['before' => $before, 'after' => [
                'registration_fee' => Setting::get('dues_registration_fee'),
                'rates' => DuesRate::orderBy('from_year')->pluck('annual_amount', 'from_year')->all(),
            ]])
            ->log('Changed dues settings');

        $n = app(DuesLedger::class)->syncAll();
        Notification::make()->title("Saved. Charges re-worked for {$n} members.")->success()->send();
    }
}
