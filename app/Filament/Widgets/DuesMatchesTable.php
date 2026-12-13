<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\DuesOpeningRecordResource;
use App\Models\DuesOpeningRecord;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Support\Facades\Auth;

/**
 * Members who joined or were approved and look like a name on the 2022/23
 * dues list, but not certainly enough to link on their own. Shown to finance
 * only while there is something to confirm.
 */
class DuesMatchesTable extends TableWidget
{
    protected static ?string $heading = 'Possible matches on the 2022/23 dues list';

    protected static ?int $sort = 2;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return (bool) Auth::user()?->can('manage dues')
            && DuesOpeningRecord::whereNull('user_id')->whereNotNull('suggested_user_id')->exists();
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(DuesOpeningRecord::query()->whereNull('user_id')->whereNotNull('suggested_user_id')->with('suggestedUser.graduatingSet')->latest('updated_at'))
            ->description('Confirming sets the member\'s balance to the figure on the list. Choose "Not them" if it is someone else.')
            ->paginated([5, 10, 25])
            ->defaultPaginationPageOption(5)
            ->columns([
                Tables\Columns\TextColumn::make('name')->label('Name on list')->description(fn (DuesOpeningRecord $r) => "Set of {$r->set_year}"),
                Tables\Columns\TextColumn::make('suggestedUser.name')->label('Member'),
                Tables\Columns\TextColumn::make('amount_due')->label('On the list')->formatStateUsing(fn (DuesOpeningRecord $record) => $record->statusLabel()),
            ])
            ->actions([
                DuesOpeningRecordResource::confirmAction(),
                DuesOpeningRecordResource::dismissAction(),
            ]);
    }
}
