<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\UserResource;
use App\Filament\Widgets\Concerns\ScopedDashboardData;
use App\Models\User;
use Filament\Tables;
use Filament\Notifications\Notification;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Support\Facades\Auth;

class PendingApprovalsTable extends TableWidget
{
    use ScopedDashboardData;

    protected static ?string $heading = 'Waiting for approval';

    protected static ?int $sort = 1;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return static::canSeeMembers();
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(static::members()->where('status', 'pending')->with(['invitedBy.graduatingSet'])->latest('created_at'))
            ->columns([
                Tables\Columns\TextColumn::make('name')->weight('medium'),
                Tables\Columns\TextColumn::make('graduatingSet.name')->label('Set')->placeholder('—'),
                Tables\Columns\TextColumn::make('chapter.name')->label('Chapter')->placeholder('—'),
                // Self sign-up, invite (and whose), app, admin or import: helps a
                // reviewer judge an unfamiliar name, and spot a set left at the
                // inviter's set when it isn't theirs.
                Tables\Columns\TextColumn::make('joined_via')
                    ->label('How they joined')
                    ->state(fn (User $record): string => \App\Support\JoinRoute::describe($record))
                    ->wrap(),
                Tables\Columns\TextColumn::make('created_at')->label('Registered')->since(),
            ])
            ->actions([
                Tables\Actions\Action::make('approve')
                    ->button()
                    ->color('success')
                    ->visible(fn (User $record): bool => Auth::user()?->canReviewMember($record) ?? false)
                    ->action(function (User $record): void {
                        UserResource::approve($record);
                        Notification::make()->title("{$record->name} approved")->success()->send();
                    }),
                Tables\Actions\Action::make('reject')
                    ->button()
                    ->outlined()
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading(fn (User $record): string => "Reject {$record->name}?")
                    ->modalDescription('They will be emailed that their registration was declined.')
                    ->modalSubmitActionLabel('Yes, reject')
                    ->visible(fn (User $record): bool => Auth::user()?->canReviewMember($record) ?? false)
                    ->action(function (User $record): void {
                        UserResource::reject($record);
                        Notification::make()->title("{$record->name} rejected")->success()->send();
                    }),
            ])
            ->headerActions([
                Tables\Actions\Action::make('review')
                    ->label('Review in Members')
                    ->icon('heroicon-m-arrow-right')
                    ->url(UserResource::getUrl('index', ['tableFilters' => ['status' => ['value' => 'pending']]])),
            ])
            ->paginated([10, 25, 50])
            ->defaultPaginationPageOption(10)
            ->emptyStateHeading('Nothing is waiting')
            ->emptyStateDescription('New sign-ups appear here until a coordinator approves them.')
            ->emptyStateIcon('heroicon-o-check-circle');
    }
}
