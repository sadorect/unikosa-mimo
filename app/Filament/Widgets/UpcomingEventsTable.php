<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\EventResource;
use App\Filament\Widgets\Concerns\ScopedDashboardData;
use App\Models\Event;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

class UpcomingEventsTable extends TableWidget
{
    use ScopedDashboardData;

    protected static ?string $heading = 'Upcoming events';

    protected static ?int $sort = 6;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return static::can('manage events');
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(Event::query()->where('status', 'approved')->where('start_at', '>=', now())->withCount('rsvps')->orderBy('start_at'))
            ->columns([
                Tables\Columns\TextColumn::make('title')->weight('medium')->limit(50),
                Tables\Columns\TextColumn::make('start_at')->label('When')->dateTime('D j M Y, H:i'),
                Tables\Columns\TextColumn::make('location')->placeholder('Online')->limit(30),
                Tables\Columns\TextColumn::make('rsvps_count')->label('RSVPs')->badge()->color('gray'),
            ])
            ->headerActions([
                Tables\Actions\Action::make('all')
                    ->label('All events')
                    ->icon('heroicon-m-arrow-right')
                    ->url(EventResource::getUrl('index')),
            ])
            ->paginated([5])
            ->defaultPaginationPageOption(5)
            ->emptyStateHeading('No upcoming events')
            ->emptyStateIcon('heroicon-o-calendar-days');
    }
}
