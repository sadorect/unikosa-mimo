<?php

namespace App\Filament\Resources;

use App\Filament\Concerns\HasPermissionGuardedResource;
use App\Filament\Resources\UserResource\Pages;
use App\Models\User;
use App\Services\Impersonation;
use App\Support\JoinRoute;
use App\Support\MemberWhatsApp;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

class UserResource extends Resource
{
    use HasPermissionGuardedResource;

    protected static string|array $permission = 'manage members';

    protected static ?string $model = User::class;
    protected static ?string $navigationIcon = 'heroicon-o-users';
    protected static ?string $navigationGroup = 'Management';
    protected static ?int $navigationSort = 1;

    /**
     * Super admins see every user. A set coordinator only ever sees members of
     * the sets they coordinate — without this the `manage members` permission
     * alone would expose (and allow deleting) every account on the platform.
     */
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();
        $user = Auth::user();

        if (! $user || $user->hasRole('super_admin')) {
            return $query;
        }

        return $query->whereIn('graduating_set_id', $user->coordinatedSets()->pluck('sets.id'));
    }

    /** A coordinator who is not a super admin. */
    protected static function isCoordinatorOnly(): bool
    {
        $user = Auth::user();

        return $user && ! $user->hasRole('super_admin') && $user->coordinatedSets()->exists();
    }

    public static function canViewAny(): bool
    {
        $user = Auth::user();

        if (! $user) {
            return false;
        }

        return $user->hasAnyPermission(['manage members']) || $user->coordinatedSets()->exists();
    }

    public static function canCreate(): bool
    {
        return Auth::user()?->hasRole('super_admin') ?? false;
    }

    public static function canEdit($record): bool
    {
        return Auth::user()?->hasRole('super_admin') ?? false;
    }

    public static function canDelete($record): bool
    {
        return Auth::user()?->hasRole('super_admin') ?? false;
    }

    public static function canDeleteAny(): bool
    {
        return Auth::user()?->hasRole('super_admin') ?? false;
    }

    /**
     * Whether the current admin may act on this particular signup.
     */
    protected static function canReview(User $record): bool
    {
        return Auth::user()?->canReviewMember($record) ?? false;
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make('Account Information')->schema([
                Forms\Components\TextInput::make('name')->required(),
                Forms\Components\TextInput::make('email')->email()->required(),
                Forms\Components\TextInput::make('phone')
                    // Lets an admin message the member straight away (Site Settings > Members switches it off).
                    ->suffixAction(
                        Forms\Components\Actions\Action::make('whatsapp')
                            ->label('WhatsApp')
                            ->tooltip('Open a WhatsApp chat with this member')
                            ->icon('heroicon-m-chat-bubble-left-right')
                            ->color('success')
                            ->url(fn (?User $record): ?string => $record ? MemberWhatsApp::link($record) : null, shouldOpenInNewTab: true)
                            ->visible(fn (?User $record): bool => $record !== null && MemberWhatsApp::enabled() && MemberWhatsApp::link($record) !== null)
                    )
                    ->helperText(function (?User $record): ?string {
                        if (! $record || ! MemberWhatsApp::enabled() || blank($record->phone)) {
                            return null;
                        }
                        $number = MemberWhatsApp::number($record->phone, $record->chapter?->country);

                        return $number
                            ? 'WhatsApp opens a chat with '.MemberWhatsApp::display($number).'. It only works if they use WhatsApp on that number.'
                            : 'This number can\'t be turned into a WhatsApp link. Add the country code (e.g. +234...).';
                    }),
                Forms\Components\Placeholder::make('join_route')
                    ->label('How they joined')
                    ->content(fn (?User $record): string => $record ? JoinRoute::describe($record) : '')
                    ->visibleOn('edit'),
                Forms\Components\TextInput::make('password')->password()->hiddenOn('edit'),
            ]),
            Forms\Components\Section::make('Personal Details')->schema([
                Forms\Components\DatePicker::make('date_of_birth'),
                Forms\Components\Select::make('gender')->options(['male' => 'Male', 'female' => 'Female', 'other' => 'Other']),
                Forms\Components\TextInput::make('profession'),
                Forms\Components\Textarea::make('bio')->rows(3),
            ]),
            Forms\Components\Section::make('Alumni Details')->schema([
                Forms\Components\Select::make('graduating_set_id')->relationship('graduatingSet', 'name')->searchable(),
                Forms\Components\TextInput::make('house'),
                Forms\Components\Select::make('chapter_id')->relationship('chapter', 'name')->searchable(),
                Forms\Components\TextInput::make('country'),
                Forms\Components\TextInput::make('city'),
            ]),
            Forms\Components\Section::make('Status & Role')->schema([
                Forms\Components\Select::make('status')->options(['pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected'])->required(),
                Forms\Components\Select::make('roles')->relationship('roles', 'name')->multiple()->preload()
                    ->disabled(fn () => !Auth::user()?->hasRole('super_admin'))
                    ->helperText('Only super admins can change role assignments.'),
            ]),
            Forms\Components\Section::make('Import Status')->schema([
                Forms\Components\Toggle::make('imported')->label('Imported Record'),
                Forms\Components\Toggle::make('account_claimed')->label('Account Claimed'),
                Forms\Components\DateTimePicker::make('imported_at')->readOnly(),
                Forms\Components\DateTimePicker::make('claimed_at')->readOnly(),
                Forms\Components\DateTimePicker::make('claim_invited_at')->label('Claim invitation sent')->readOnly(),
                Forms\Components\Placeholder::make('import_meta_view')
                    ->label('Registration form answers (admin only)')
                    ->visible(fn (?User $record): bool => ! empty($record?->import_meta))
                    ->content(fn (?User $record) => static::importMetaHtml($record)),
            ])->collapsible(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['invitedBy.graduatingSet', 'badges'])
                ->withCount(['invitees as approved_invitees_count' => fn (Builder $q) => $q->where('status', 'approved')]))
            ->columns([
                // Presence sits next to the name because "is this person around
                // at all" changes how you read everything else in the row.
                Tables\Columns\TextColumn::make('presence')
                    ->label('')
                    ->state(fn (User $record) => match ($record->presence()) {
                        'online' => 'Online',
                        'away' => 'Recently active',
                        'offline' => 'Offline',
                        default => 'Never signed in',
                    })
                    ->badge()
                    ->color(fn (User $record) => match ($record->presence()) {
                        'online' => 'success',
                        'away' => 'warning',
                        'offline' => 'gray',
                        default => 'danger',
                    })
                    ->tooltip(fn (User $record) => $record->last_seen_at
                        ? 'Last seen '.$record->last_seen_at->diffForHumans()
                        : 'This account has never signed in.'),
                Tables\Columns\TextColumn::make('name')->searchable(),
                Tables\Columns\TextColumn::make('email')->searchable(),
                Tables\Columns\TextColumn::make('graduatingSet.name')->label('Set'),
                Tables\Columns\TextColumn::make('chapter.name')->label('Chapter'),
                Tables\Columns\TextColumn::make('status')->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'pending' => 'warning',
                        'approved' => 'success',
                        'rejected' => 'danger',
                        default => 'gray',
                    }),
                Tables\Columns\IconColumn::make('imported')->boolean()->label('Imported'),
                Tables\Columns\IconColumn::make('account_claimed')->boolean()->label('Claimed'),
                Tables\Columns\TextColumn::make('roles.name')->label('Role')->badge(),
                Tables\Columns\TextColumn::make('joined_via')
                    ->label('How they joined')
                    ->state(fn (User $record): string => JoinRoute::describe($record))
                    ->wrap()
                    ->toggleable(),
                // Invitees whose membership was approved: what recruiter badges count.
                Tables\Columns\TextColumn::make('approved_invitees_count')
                    ->label('Brought in')
                    ->numeric()
                    ->sortable()
                    ->description(fn (User $record): string => collect(\App\Support\Badges::display($record->badges->pluck('badge')))
                        ->map(fn ($b) => $b['icon'].' '.$b['name'])->implode(', '))
                    ->toggleable(),
                Tables\Columns\TextColumn::make('reviewedBy.name')->label('Reviewed by')->placeholder('—')->toggleable(),
                Tables\Columns\TextColumn::make('reviewed_at')->dateTime()->label('Reviewed at')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                // Relative for scanning, exact on hover for anything that has to
                // be reported or acted on.
                Tables\Columns\TextColumn::make('last_seen_at')
                    ->label('Last seen')
                    ->placeholder('Never')
                    ->sortable()
                    ->since()
                    ->tooltip(fn (User $record) => $record->last_seen_at?->toDayDateTimeString()),
                Tables\Columns\TextColumn::make('created_at')->dateTime()->label('Joined')->sortable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')->options(['pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected']),
                Tables\Filters\SelectFilter::make('graduating_set_id')->relationship('graduatingSet', 'name'),
                Tables\Filters\SelectFilter::make('chapter_id')->relationship('chapter', 'name'),
                Tables\Filters\SelectFilter::make('joined_via')
                    ->label('How they joined')
                    ->options(JoinRoute::options() + ['unknown' => 'Signed up (not recorded)'])
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? null) {
                        null, '' => $query,
                        'unknown' => $query->whereNull('joined_via'),
                        default => $query->where('joined_via', $data['value']),
                    }),
                Tables\Filters\TernaryFilter::make('imported')->label('Imported'),
                Tables\Filters\TernaryFilter::make('account_claimed')->label('Claimed'),
                Tables\Filters\TernaryFilter::make('claim_invited_at')
                    ->label('Claim invitation')
                    ->nullable()
                    ->trueLabel('Sent')
                    ->falseLabel('Not sent'),
                Tables\Filters\TernaryFilter::make('email_bounced_at')
                    ->label('Email bounced')
                    ->nullable(),
                Tables\Filters\TernaryFilter::make('email_opt_out_at')
                    ->label('Stopped all email')
                    ->nullable(),
                Tables\Filters\SelectFilter::make('presence')
                    ->label('Activity')
                    ->options([
                        'online' => 'Online now',
                        'today' => 'Active today',
                        'week' => 'Active this week',
                        'month' => 'Active this month',
                        'dormant' => 'Not seen in 30 days',
                        'never' => 'Never signed in',
                    ])
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? null) {
                        'online' => $query->online(),
                        'today' => $query->seenSince(now()->startOfDay()),
                        'week' => $query->seenSince(now()->subWeek()),
                        'month' => $query->seenSince(now()->subMonth()),
                        // Dormant means seen once and then not since; an
                        // account that never signed in is a different problem
                        // and has its own option.
                        'dormant' => $query->whereNotNull('last_seen_at')->where('last_seen_at', '<', now()->subDays(30)),
                        'never' => $query->whereNull('last_seen_at'),
                        default => $query,
                    }),
            ])
            ->headerActions([
                // Coordinators take away their own sets only; the platform-wide
                // export stays a super admin page.
                Tables\Actions\Action::make('export_my_sets')
                    ->label('Export my set')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->visible(fn (): bool => static::isCoordinatorOnly())
                    ->action(function () {
                        $user = Auth::user();

                        activity('members')
                            ->causedBy($user)
                            ->event('export.set')
                            ->log('Exported the members of their own set(s)');

                        return \Maatwebsite\Excel\Facades\Excel::download(
                            new \App\Exports\SetMembersExport(static::getEloquentQuery()),
                            'set_members_'.now()->format('Y-m-d').'.xlsx',
                        );
                    }),
            ])
            ->actions([
                Tables\Actions\EditAction::make()
                    ->visible(fn (): bool => Auth::user()?->hasRole('super_admin') ?? false),
                Tables\Actions\Action::make('impersonate')
                    ->label('Sign in as')
                    ->icon('heroicon-o-arrow-right-end-on-rectangle')
                    ->color('gray')
                    ->visible(fn (User $record): bool => app(Impersonation::class)->denialReason(Auth::user(), $record) === null)
                    ->requiresConfirmation()
                    ->modalHeading(fn (User $record): string => "Sign in as {$record->name}?")
                    ->modalDescription('You will see the site exactly as this member does until you choose "Stop" in the banner or sign out. The switch is recorded in the activity log.')
                    ->modalSubmitActionLabel('Sign in')
                    ->action(function (User $record) {
                        $impersonation = app(Impersonation::class);

                        // Re-checked at submit time: the row may be stale by now.
                        if ($impersonation->denialReason(Auth::user(), $record) !== null) {
                            return null;
                        }

                        $impersonation->start(Auth::user(), $record);

                        return redirect()->route('dashboard');
                    }),
                Tables\Actions\Action::make('resume_email')
                    ->label('Resume email')
                    ->icon('heroicon-o-envelope')
                    ->visible(fn (User $record): bool => (Auth::user()?->hasRole('super_admin') ?? false) && $record->email_bounced_at !== null)
                    ->requiresConfirmation()
                    ->modalDescription('Emails to this address came back undelivered, so non-essential email stopped. Resume only if the address has been fixed or the bounce was a mistake.')
                    ->action(function (User $record) {
                        $record->forceFill(['email_bounced_at' => null])->saveQuietly();
                        activity('members')->performedOn($record)->causedBy(Auth::user())->log('Resumed email after a bounce');
                    }),
                Tables\Actions\Action::make('send_claim_invitation')
                    ->label(fn (User $record): string => $record->claim_invited_at ? 'Resend claim invitation' : 'Send claim invitation')
                    ->icon('heroicon-o-envelope')
                    ->color('info')
                    ->visible(fn (User $record): bool => static::canInvite($record))
                    ->requiresConfirmation()
                    ->modalHeading(fn (User $record): string => "Email {$record->name} their claim link?")
                    ->modalDescription(fn (User $record): string => 'Sends the "Imported Member: Claim Your Profile" email template to ' . $record->email . '.'
                        . ($record->claim_invited_at ? ' Last sent ' . $record->claim_invited_at->diffForHumans() . '.' : ''))
                    ->action(function (User $record): void {
                        if (static::canInvite($record)) {
                            static::sendClaimInvitations(collect([$record]));
                            \Filament\Notifications\Notification::make()->title('Invitation queued')->success()->send();
                        }
                    }),
                Tables\Actions\Action::make('approve')
                    ->label('Approve')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->visible(fn (User $record): bool => $record->status === 'pending' && static::canReview($record))
                    ->action(function (User $record): void {
                        static::approve($record);
                    })
                    ->requiresConfirmation(),
                Tables\Actions\Action::make('reject')
                    ->label('Reject')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(fn (User $record): bool => $record->status === 'pending' && static::canReview($record))
                    ->action(function (User $record): void {
                        static::reject($record);
                    })
                    ->requiresConfirmation(),
                Tables\Actions\DeleteAction::make()
                    ->visible(fn (): bool => Auth::user()?->hasRole('super_admin') ?? false),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\BulkAction::make('approve_selected')
                        ->label('Approve Selected')
                        ->icon('heroicon-o-check-circle')
                        ->color('success')
                        ->action(function ($records): void {
                            foreach ($records as $record) {
                                if (static::canReview($record)) {
                                    static::approve($record);
                                }
                            }
                        })
                        ->requiresConfirmation(),
                    Tables\Actions\BulkAction::make('reject_selected')
                        ->label('Reject Selected')
                        ->icon('heroicon-o-x-circle')
                        ->color('danger')
                        ->action(function ($records): void {
                            foreach ($records as $record) {
                                if (static::canReview($record)) {
                                    static::reject($record);
                                }
                            }
                        })
                        ->requiresConfirmation(),
                    Tables\Actions\BulkAction::make('send_claim_invitations')
                        ->label('Send claim invitations')
                        ->icon('heroicon-o-envelope')
                        ->color('info')
                        ->visible(fn (): bool => Auth::user()?->hasRole('super_admin') ?? false)
                        ->requiresConfirmation()
                        ->modalHeading('Email the claim link to the selected members?')
                        ->modalDescription('Only imported members who have not claimed yet and have not already been invited are emailed; everyone else selected is left out. '
                            . 'To protect the sending domain\'s reputation the emails go out one every ' . self::INVITE_SPACING_SECONDS . ' seconds, so a large batch takes a while to finish. '
                            . 'To send again to someone already invited, use the row action.')
                        ->deselectRecordsAfterCompletion()
                        ->action(function ($records): void {
                            $eligible = $records->filter(fn (User $u) => static::canInvite($u) && $u->claim_invited_at === null);
                            $count = static::sendClaimInvitations($eligible);
                            $left = $records->count() - $count;
                            $minutes = (int) ceil($count * self::INVITE_SPACING_SECONDS / 60);
                            \Filament\Notifications\Notification::make()
                                ->title("{$count} invitation(s) queued")
                                ->body(($count ? "They will all have gone out in about {$minutes} minute(s). " : '') . ($left ? "{$left} selected member(s) were left out (already invited, already claimed or not imported)." : ''))
                                ->success()
                                ->send();
                        }),
                    Tables\Actions\DeleteBulkAction::make()
                        ->visible(fn (): bool => Auth::user()?->hasRole('super_admin') ?? false),
                ]),
            ]);
    }

    /** Gap between queued invitation emails, so a big batch does not look like a spam burst. */
    public const INVITE_SPACING_SECONDS = 20;

    /** Only super admins send invitations, and only to imported, unclaimed profiles. */
    public static function canInvite(User $record): bool
    {
        return (Auth::user()?->hasRole('super_admin') ?? false)
            && $record->imported
            && ! $record->account_claimed;
    }

    /**
     * Queue a claim invitation for each member, spaced out, and record when.
     *
     * @param  \Illuminate\Support\Collection<int, User>  $members
     */
    public static function sendClaimInvitations($members): int
    {
        $count = 0;
        foreach ($members->values() as $i => $member) {
            $member->forceFill(['claim_invited_at' => now()])->save();
            $member->notify((new \App\Notifications\ClaimInvitationNotification())
                ->delay(now()->addSeconds($i * self::INVITE_SPACING_SECONDS)));
            $count++;
        }

        activity('members')
            ->causedBy(Auth::user())
            ->withProperties(['user_ids' => $members->pluck('id')->values()->all()])
            ->log("Sent {$count} claim invitation(s)");

        return $count;
    }

    /** The registration form answers kept for an imported member, as a small table. */
    protected static function importMetaHtml(?User $record): \Illuminate\Support\HtmlString
    {
        $rows = '';
        foreach ((array) $record?->import_meta as $key => $value) {
            $value = is_array($value) ? implode(', ', $value) : (string) $value;
            $rows .= '<tr><td style="padding:2px 12px 2px 0;vertical-align:top;color:#6b7280">' . e(str_replace('_', ' ', ucfirst($key)))
                . '</td><td style="padding:2px 0">' . e($value) . '</td></tr>';
        }

        return new \Illuminate\Support\HtmlString('<table style="font-size:0.875rem">' . $rows . '</table>');
    }

    /** Approve a signup, recording who did it, and tell the member. */
    public static function approve(User $record): void
    {
        app(\App\Services\MemberReview::class)->approve($record, Auth::user());
    }

    /** Reject a signup, recording who did it, and tell the member. */
    public static function reject(User $record): void
    {
        app(\App\Services\MemberReview::class)->reject($record, Auth::user());
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListUsers::route('/'),
            'create' => Pages\CreateUser::route('/create'),
            'edit' => Pages\EditUser::route('/{record}/edit'),
        ];
    }
}
