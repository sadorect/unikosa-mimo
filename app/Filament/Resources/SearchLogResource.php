<?php

namespace App\Filament\Resources;

use App\Filament\Resources\SearchLogResource\Pages;
use App\Models\Chapter;
use App\Models\SearchLog;
use App\Models\Set;
use App\Support\ServiceCategories;
use Filament\Forms;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/**
 * Who searched for what. Super admins only, and read only: a log that can be
 * edited is not much of a log. Old rows are removed by the daily prune.
 */
class SearchLogResource extends Resource
{
    protected static ?string $model = SearchLog::class;
    protected static ?string $navigationIcon = 'heroicon-o-magnifying-glass';
    protected static ?string $navigationGroup = 'Settings';
    protected static ?string $navigationLabel = 'Search Log';
    protected static ?int $navigationSort = 52;

    public static function canViewAny(): bool
    {
        return Auth::user()?->hasRole('super_admin') ?? false;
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

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['user', 'impersonator']))
            ->columns([
                Tables\Columns\TextColumn::make('searched_at')->label('When')->dateTime()->sortable(),
                Tables\Columns\TextColumn::make('who')
                    ->state(fn (SearchLog $record) => $record->user?->name ?? ($record->ip_address ? 'Signed-out visitor' : 'Deleted account'))
                    ->description(fn (SearchLog $record) => $record->impersonator
                        ? "by {$record->impersonator->name}, signed in as them"
                        : ($record->user?->email ?? $record->ip_address)),
                Tables\Columns\TextColumn::make('source')->label('Where')->badge()
                    ->formatStateUsing(fn (string $state) => SearchLog::SOURCES[$state] ?? $state),
                Tables\Columns\TextColumn::make('term')->label('Searched for')->searchable()->wrap()->placeholder('(filters only)'),
                Tables\Columns\TextColumn::make('filtered_by')->label('Filters')->wrap()
                    ->state(fn (SearchLog $record) => static::describeFilters($record->filters ?? [])),
                Tables\Columns\TextColumn::make('results_count')->label('Results')->sortable(),
            ])
            ->defaultSort('searched_at', 'desc')
            ->filters([
                Tables\Filters\SelectFilter::make('source')->label('Where')->options(SearchLog::SOURCES),
                Tables\Filters\SelectFilter::make('user_id')->label('Member')->relationship('user', 'name')->searchable(),
                Tables\Filters\Filter::make('found_nothing')->query(fn (Builder $query) => $query->where('results_count', 0)),
                Tables\Filters\Filter::make('period')
                    ->form([Forms\Components\DatePicker::make('from'), Forms\Components\DatePicker::make('until')])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['from'] ?? null, fn (Builder $q, $date) => $q->whereDate('searched_at', '>=', $date))
                        ->when($data['until'] ?? null, fn (Builder $q, $date) => $q->whereDate('searched_at', '<=', $date))),
            ]);
    }

    /** @return array<int, string> */
    public static function describeFilters(array $filters): array
    {
        $names = once(fn () => [
            'set_id' => Set::pluck('name', 'id')->all(),
            'chapter_id' => Chapter::pluck('name', 'id')->all(),
            'service' => ServiceCategories::labels(),
        ]);
        $labels = ['set_id' => 'Set', 'chapter_id' => 'Chapter', 'service' => 'Service', 'for_hire' => 'Available for hire only'];

        return array_values(array_map(
            fn (string $key, $value) => $key === 'for_hire'
                ? $labels[$key]
                : ($labels[$key] ?? ucfirst($key)).': '.($names[$key][$value] ?? $value),
            array_keys($filters),
            $filters,
        ));
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListSearchLogs::route('/')];
    }
}
