<?php

namespace App\Filament\Resources;

use App\Filament\Resources\DuesBalanceResource\Pages;
use App\Models\DuesLedgerEntry;
use App\Models\Set;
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
 * Members' annual-dues balances. Finance and super admins see everyone;
 * holders of "view set dues balances" see only the sets they coordinate.
 * Payments and adjustments need "manage dues" and are logged under 'dues'.
 */
class DuesBalanceResource extends Resource
{
    protected static ?string $model = User::class;
    protected static ?string $slug = 'dues-balances';
    protected static ?string $navigationIcon = 'heroicon-o-banknotes';
    protected static ?string $navigationGroup = 'Finance';
    protected static ?string $navigationLabel = 'Dues balances';
    protected static ?string $modelLabel = 'dues balance';
    protected static ?string $pluralModelLabel = 'Dues balances';
    protected static ?int $navigationSort = 20;

    public static function canViewAny(): bool
    {
        return (bool) Auth::user()?->hasAnyPermission(['view dues balances', 'view set dues balances']);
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

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()
            ->where(fn (Builder $q) => $q->where('status', 'approved')->orWhereHas('duesEntries'))
            ->withSum('duesEntries as dues_balance', 'amount')
            ->with('graduatingSet:id,name,year', 'duesOpeningRecord:id,user_id');

        $user = Auth::user();
        if (! $user) {
            return $query->whereRaw('1 = 0');
        }
        if ($user->can('view dues balances')) {
            return $query;
        }
        if ($user->can('view set dues balances')) {
            return $query->whereIn('graduating_set_id', $user->coordinatedSets()->select('sets.id'));
        }

        return $query->whereRaw('1 = 0');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->columns([
                Tables\Columns\TextColumn::make('name')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('graduatingSet.name')->label('Set')->placeholder('No set'),
                Tables\Columns\TextColumn::make('dues_balance')
                    ->label('Balance')
                    ->sortable()
                    ->formatStateUsing(fn ($state) => self::balanceLabel((int) $state))
                    ->color(fn ($state) => (int) $state > 0 ? 'danger' : ((int) $state < 0 ? 'success' : 'gray')),
                Tables\Columns\IconColumn::make('duesOpeningRecord.id')
                    ->label('On 2022/23 list')
                    ->boolean()
                    ->getStateUsing(fn (User $record) => $record->duesOpeningRecord !== null),
                Tables\Columns\IconColumn::make('account_claimed')->label('Claimed')->boolean(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('graduating_set_id')
                    ->label('Set')
                    ->options(fn () => Set::orderBy('year')->pluck('name', 'id')->all()),
                Tables\Filters\TernaryFilter::make('owing')
                    ->label('Balance')
                    ->placeholder('All')
                    ->trueLabel('Owes money')
                    ->falseLabel('Up to date or in credit')
                    ->queries(
                        true: fn (Builder $q) => $q->whereRaw('(select coalesce(sum(amount), 0) from dues_ledger_entries where dues_ledger_entries.user_id = users.id) > 0'),
                        false: fn (Builder $q) => $q->whereRaw('(select coalesce(sum(amount), 0) from dues_ledger_entries where dues_ledger_entries.user_id = users.id) <= 0'),
                    ),
                Tables\Filters\TernaryFilter::make('on_list')
                    ->label('On 2022/23 list')
                    ->queries(
                        true: fn (Builder $q) => $q->whereHas('duesOpeningRecord'),
                        false: fn (Builder $q) => $q->whereDoesntHave('duesOpeningRecord'),
                    ),
            ])
            ->actions([
                Tables\Actions\Action::make('statement')
                    ->label('Statement')
                    ->icon('heroicon-o-document-text')
                    ->modalHeading(fn (User $record) => "Dues statement — {$record->name}")
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close')
                    ->modalContent(function (User $record) {
                        $ledger = app(DuesLedger::class);
                        $ledger->sync($record);

                        return view('filament.dues.statement', [
                            'lines' => $ledger->statement($record),
                            'balance' => $ledger->balance($record),
                        ]);
                    }),

                Tables\Actions\Action::make('recordPayment')
                    ->label('Record payment')
                    ->icon('heroicon-o-plus-circle')
                    ->color('success')
                    ->visible(fn () => Auth::user()?->can('manage dues'))
                    ->form([
                        Forms\Components\TextInput::make('amount')->label('Amount (₦)')->numeric()->minValue(1)->required(),
                        Forms\Components\DatePicker::make('paid_on')->label('Date paid')->default(now())->maxDate(now())->required(),
                        Forms\Components\Select::make('method')->options(DuesLedgerEntry::METHODS)->default('bank_transfer')->required(),
                        Forms\Components\TextInput::make('reference')->label('Bank or receipt reference')->maxLength(120),
                        Forms\Components\TextInput::make('note')->maxLength(150),
                    ])
                    ->action(function (User $record, array $data) {
                        abort_unless(Auth::user()?->can('manage dues'), 403);
                        app(DuesLedger::class)->recordPayment(
                            $record, (int) round(((float) $data['amount']) * 100), $data['paid_on'],
                            $data['method'], $data['reference'] ?? null, $data['note'] ?? null, Auth::user(),
                        );
                        Notification::make()->title('Payment recorded')->success()->send();
                    }),

                Tables\Actions\Action::make('adjust')
                    ->label('Adjust')
                    ->icon('heroicon-o-adjustments-horizontal')
                    ->color('gray')
                    ->visible(fn () => Auth::user()?->can('manage dues'))
                    ->form([
                        Forms\Components\Radio::make('direction')
                            ->options(['reduce' => 'Reduce what they owe (waiver, credit, correction)', 'increase' => 'Add to what they owe (correction)'])
                            ->default('reduce')->required(),
                        Forms\Components\TextInput::make('amount')->label('Amount (₦)')->numeric()->minValue(1)->required(),
                        Forms\Components\TextInput::make('reason')->required()->maxLength(150),
                    ])
                    ->action(function (User $record, array $data) {
                        abort_unless(Auth::user()?->can('manage dues'), 403);
                        $kobo = (int) round(((float) $data['amount']) * 100);
                        try {
                            app(DuesLedger::class)->recordAdjustment($record, $data['direction'] === 'reduce' ? -$kobo : $kobo, $data['reason'], Auth::user());
                        } catch (InvalidArgumentException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }
                        Notification::make()->title('Adjustment recorded')->success()->send();
                    }),
            ])
            ->bulkActions([]);
    }

    public static function balanceLabel(int $kobo): string
    {
        return match (true) {
            $kobo > 0 => DuesLedgerEntry::naira($kobo) . ' owed',
            $kobo < 0 => DuesLedgerEntry::naira(-$kobo) . ' credit',
            default => 'Up to date',
        };
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListDuesBalances::route('/')];
    }
}
