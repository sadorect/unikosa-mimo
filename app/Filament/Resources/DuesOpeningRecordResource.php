<?php

namespace App\Filament\Resources;

use App\Filament\Resources\DuesOpeningRecordResource\Pages;
use App\Models\DuesOpeningRecord;
use App\Models\User;
use App\Services\DuesLedger;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;

/**
 * The association's 2022/23 dues list, one row per name. Linking a row to a
 * member sets that member's balance at the end of the list's year to the
 * figure on the list.
 */
class DuesOpeningRecordResource extends Resource
{
    protected static ?string $model = DuesOpeningRecord::class;
    protected static ?string $slug = 'dues-records';
    protected static ?string $navigationIcon = 'heroicon-o-list-bullet';
    protected static ?string $navigationGroup = 'Finance';
    protected static ?string $navigationLabel = 'Dues list 2022/23';
    protected static ?string $modelLabel = 'dues list entry';
    protected static ?int $navigationSort = 21;

    public static function canViewAny(): bool
    {
        return (bool) Auth::user()?->can('manage dues');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit($record): bool
    {
        return false;
    }

    public static function canDelete($record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function getNavigationBadge(): ?string
    {
        $n = DuesOpeningRecord::whereNull('user_id')->whereNotNull('suggested_user_id')->count();

        return $n ? (string) $n : null;
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Suggested matches waiting to be confirmed';
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort(fn (Builder $q) => $q->orderBy('set_year')->orderBy('sn'))
            ->columns([
                Tables\Columns\TextColumn::make('set_year')->label('Set')->sortable(),
                Tables\Columns\TextColumn::make('sn')->label('#'),
                Tables\Columns\TextColumn::make('name')->label('Name on list')->searchable(),
                Tables\Columns\TextColumn::make('amount_due')->label('On the list')
                    ->formatStateUsing(fn ($state, DuesOpeningRecord $record) => $record->statusLabel()),
                Tables\Columns\TextColumn::make('note')->placeholder('—')->wrap()->color('warning'),
                Tables\Columns\TextColumn::make('user.name')->label('Linked member')->placeholder('—')
                    ->description(fn (DuesOpeningRecord $r) => $r->user_id ? null : ($r->suggestedUser ? 'Suggested: ' . $r->suggestedUser->name : null)),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('state')
                    ->options(['linked' => 'Linked', 'suggested' => 'Suggested match to confirm', 'unlinked' => 'Not linked'])
                    ->query(fn (Builder $q, array $data) => match ($data['value'] ?? null) {
                        'linked' => $q->whereNotNull('user_id'),
                        'suggested' => $q->whereNull('user_id')->whereNotNull('suggested_user_id'),
                        'unlinked' => $q->whereNull('user_id'),
                        default => $q,
                    }),
                Tables\Filters\SelectFilter::make('set_year')->label('Set')
                    ->options(fn () => DuesOpeningRecord::query()->distinct()->orderBy('set_year')->pluck('set_year', 'set_year')->all()),
                Tables\Filters\Filter::make('has_note')->label('Has a note (check these)')
                    ->query(fn (Builder $q) => $q->whereNotNull('note')),
            ])
            ->actions([
                self::confirmAction(),

                self::dismissAction(),

                Tables\Actions\Action::make('link')
                    ->label('Link')
                    ->icon('heroicon-o-link')
                    ->visible(fn (DuesOpeningRecord $r) => $r->user_id === null)
                    ->form(fn (DuesOpeningRecord $r) => [
                        Forms\Components\Select::make('user_id')
                            ->label('Member')
                            ->searchable()
                            ->required()
                            ->helperText('Members of the same set are listed first; you can search any approved member.')
                            ->options(fn () => User::where('status', 'approved')
                                ->whereHas('graduatingSet', fn ($q) => $q->where('year', $r->set_year))
                                ->whereDoesntHave('duesOpeningRecord')
                                ->orderBy('name')->pluck('name', 'id')->all())
                            ->getSearchResultsUsing(fn (string $search) => User::where('status', 'approved')
                                ->whereDoesntHave('duesOpeningRecord')
                                ->whereRaw('lower(name) like ?', ['%' . mb_strtolower($search) . '%'])
                                ->with('graduatingSet:id,name')
                                ->limit(30)->get()
                                ->mapWithKeys(fn (User $u) => [$u->id => $u->name . ' (' . ($u->graduatingSet?->name ?? 'no set') . ')'])
                                ->all())
                            ->getOptionLabelUsing(fn ($value) => User::find($value)?->name),
                    ])
                    ->action(fn (DuesOpeningRecord $r, array $data) => self::doLink($r, User::find($data['user_id']))),

                Tables\Actions\Action::make('unlink')
                    ->label('Unlink')
                    ->icon('heroicon-o-x-mark')
                    ->color('danger')
                    ->visible(fn (DuesOpeningRecord $r) => $r->user_id !== null)
                    ->requiresConfirmation()
                    ->modalDescription('The member\'s balance goes back to being worked out from the rules alone, as if they were not on the list.')
                    ->action(function (DuesOpeningRecord $r) {
                        abort_unless(Auth::user()?->can('manage dues'), 403);
                        app(DuesLedger::class)->unlink($r, Auth::user());
                        Notification::make()->title('Unlinked')->success()->send();
                    }),
            ])
            ->bulkActions([]);
    }

    public static function doLink(DuesOpeningRecord $record, ?User $member): void
    {
        abort_unless(Auth::user()?->can('manage dues'), 403);
        if (! $member) {
            Notification::make()->title('Member not found')->danger()->send();

            return;
        }

        try {
            app(DuesLedger::class)->link($record, $member, Auth::user());
        } catch (InvalidArgumentException $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            return;
        }

        $record->update(['suggested_user_id' => null]);
        Notification::make()->title("Linked to {$member->name}")->success()->send();
    }

    /** "Not them": clears a wrong suggestion so the name goes back to unlinked. */
    public static function dismissAction(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('dismissSuggestion')
            ->label('Not them')
            ->icon('heroicon-o-no-symbol')
            ->color('gray')
            ->visible(fn (DuesOpeningRecord $r) => $r->user_id === null && $r->suggested_user_id !== null)
            ->requiresConfirmation()
            ->action(function (DuesOpeningRecord $r) {
                abort_unless(Auth::user()?->can('manage dues'), 403);
                activity('dues')->causedBy(Auth::user())
                    ->withProperties(['record_id' => $r->id, 'name' => $r->name, 'suggested_user_id' => $r->suggested_user_id])
                    ->log('Dismissed a suggested dues-record match');
                $r->update(['suggested_user_id' => null]);
                Notification::make()->title('Suggestion dismissed')->success()->send();
            });
    }

    public static function confirmAction(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('confirmSuggestion')
            ->label('Confirm match')
            ->icon('heroicon-o-check')
            ->color('success')
            ->visible(fn (DuesOpeningRecord $r) => $r->user_id === null && $r->suggested_user_id !== null)
            ->requiresConfirmation()
            ->modalDescription(fn (DuesOpeningRecord $r) => "Link \"{$r->name}\" ({$r->set_year}) to member {$r->suggestedUser?->name}?")
            ->action(fn (DuesOpeningRecord $r) => self::doLink($r, $r->suggestedUser));
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListDuesOpeningRecords::route('/')];
    }
}
