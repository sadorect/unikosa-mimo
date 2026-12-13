<?php

namespace App\Filament\Resources\DuesBalanceResource\Pages;

use App\Filament\Resources\DuesBalanceResource;
use App\Models\DuesLedgerEntry;
use App\Services\DuesLedger;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\Auth;

class ListDuesBalances extends ListRecords
{
    protected static string $resource = DuesBalanceResource::class;

    public function getSubheading(): ?string
    {
        $owed = (int) DuesBalanceResource::getEloquentQuery()->get()->sum(fn ($u) => max(0, (int) $u->dues_balance));

        return 'Total outstanding across this list: ' . DuesLedgerEntry::naira($owed)
            . '. Charges are worked out nightly from each member\'s set (registration, then a yearly due from the year after graduation).';
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('recalculate')
                ->label('Recalculate all')
                ->icon('heroicon-o-arrow-path')
                ->color('gray')
                ->visible(fn () => Auth::user()?->can('manage dues'))
                ->requiresConfirmation()
                ->modalDescription('Re-works every member\'s charges from the current rates and sets. Payments and adjustments are not touched. This also runs every night.')
                ->action(function () {
                    $n = app(DuesLedger::class)->syncAll();
                    Notification::make()->title("Recalculated {$n} members")->success()->send();
                }),
        ];
    }
}
