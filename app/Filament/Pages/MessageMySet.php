<?php

namespace App\Filament\Pages;

use App\Models\Set;
use App\Services\SetBroadcast;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;

/** Email everyone in a set you coordinate. Super admins may write to any set. */
class MessageMySet extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-envelope';
    protected static ?string $navigationGroup = 'Management';
    protected static ?int $navigationSort = 4;
    protected static ?string $title = 'Message my set';
    protected static ?string $slug = 'message-my-set';
    protected static string $view = 'filament.pages.message-my-set';

    public ?array $data = [];

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user && ($user->hasRole('super_admin') || $user->coordinatedSets()->exists());
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        $sets = SetBroadcast::setsFor(Auth::user());

        $this->form->fill([
            'set_id' => $sets->count() === 1 ? $sets->first()->id : null,
            'copy_to_me' => true,
        ]);
    }

    public function form(Form $form): Form
    {
        $user = Auth::user();

        return $form
            ->schema([
                Forms\Components\Select::make('set_id')
                    ->label('Set')
                    ->options(fn () => SetBroadcast::setsFor($user)->pluck('name', 'id'))
                    ->required()
                    ->live()
                    ->helperText(function (Forms\Get $get) use ($user) {
                        $set = Set::find($get('set_id'));
                        if (! $set) {
                            return null;
                        }

                        $count = SetBroadcast::recipientsQuery($set, $user)->count();
                        $left = max(0, SetBroadcast::MAX_PER_DAY - SetBroadcast::sentToday($set));

                        return "Goes to {$count} approved ".str('member')->plural($count)." who haven't switched set messages off. "
                            ."Each person gets their own email, so nobody sees anyone else's address. {$left} of ".SetBroadcast::MAX_PER_DAY.' messages left for this set today.';
                    }),
                Forms\Components\TextInput::make('subject')
                    ->required()
                    ->maxLength(150),
                Forms\Components\Textarea::make('body')
                    ->label('Message')
                    ->required()
                    ->rows(10)
                    ->maxLength(5000)
                    ->helperText('Leave a blank line between paragraphs. Replies go to your own email address.'),
                Forms\Components\Toggle::make('copy_to_me')
                    ->label('Send me a copy')
                    ->default(true),
            ])
            ->statePath('data');
    }

    public function send(): void
    {
        abort_unless(static::canAccess(), 403);

        $data = $this->form->getState();
        $set = Set::findOrFail($data['set_id']);

        $result = SetBroadcast::send(Auth::user(), $set, $data['subject'], $data['body'], (bool) ($data['copy_to_me'] ?? false));

        Notification::make()
            ->title("Queued for {$result['sent']} ".str('recipient')->plural($result['sent']).'.')
            ->body('Emails go out a few seconds apart'.($result['opted_out'] ? "; {$result['opted_out']} opted out and were left out." : '.'))
            ->success()
            ->send();

        $this->form->fill(['set_id' => $set->id, 'copy_to_me' => true]);
    }
}
