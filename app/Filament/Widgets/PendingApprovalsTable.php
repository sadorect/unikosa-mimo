<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\UserResource;
use App\Filament\Widgets\Concerns\ScopedDashboardData;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

class PendingApprovalsTable extends TableWidget
{
    use ScopedDashboardData;

    protected static ?string $heading = 'Waiting for approval';

    protected static ?int $sort = 5;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return static::canSeeMembers();
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(static::members()->where('status', 'pending')->latest('created_at'))
            ->columns([
                Tables\Columns\TextColumn::make('name')->weight('medium'),
                Tables\Columns\TextColumn::make('graduatingSet.name')->label('Set')->placeholder('—'),
                Tables\Columns\TextColumn::make('chapter.name')->label('Chapter')->placeholder('—'),
                Tables\Columns\TextColumn::make('created_at')->label('Registered')->since(),
            ])
            ->headerActions([
                Tables\Actions\Action::make('review')
                    ->label('Review in Members')
                    ->icon('heroicon-m-arrow-right')
                    ->url(UserResource::getUrl('index')),
            ])
            ->paginated([5])
            ->defaultPaginationPageOption(5)
            ->emptyStateHeading('Nothing is waiting')
            ->emptyStateDescription('New sign-ups appear here until a coordinator approves them.')
            ->emptyStateIcon('heroicon-o-check-circle');
    }
}
