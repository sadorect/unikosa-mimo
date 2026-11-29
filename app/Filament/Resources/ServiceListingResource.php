<?php

namespace App\Filament\Resources;

use App\Filament\Concerns\HasPermissionGuardedResource;
use App\Filament\Resources\ServiceListingResource\Pages;
use App\Models\ServiceListing;
use App\Support\ServiceCategories;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/**
 * Members publish these themselves and they show at once. Admins can read them,
 * take one down and put it back, but not write or rewrite one in a member's name.
 */
class ServiceListingResource extends Resource
{
    use HasPermissionGuardedResource;

    protected static string|array $permission = 'manage business listings';

    protected static ?string $model = ServiceListing::class;
    protected static ?string $modelLabel = 'hire listing';
    protected static ?string $navigationLabel = 'Available for Hire';
    protected static ?string $navigationIcon = 'heroicon-o-wrench-screwdriver';
    protected static ?string $navigationGroup = 'Content';
    protected static ?int $navigationSort = 17;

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
            ->modifyQueryUsing(fn (Builder $query) => $query->with('user'))
            ->columns([
                Tables\Columns\TextColumn::make('user.name')->label('Member')->searchable(),
                Tables\Columns\TextColumn::make('services')
                    ->state(fn (ServiceListing $record) => $record->categoryLabels())
                    ->badge()->wrap(),
                Tables\Columns\TextColumn::make('description')->wrap()->limit(160)
                    ->tooltip(fn (ServiceListing $record) => $record->description)->searchable(),
                Tables\Columns\TextColumn::make('areas')->wrap()->searchable(),
                Tables\Columns\TextColumn::make('portfolio_url')->label('Portfolio')->limit(30)
                    ->url(fn (ServiceListing $record) => $record->portfolio_url, shouldOpenInNewTab: true),
                Tables\Columns\TextColumn::make('state')
                    ->label('Status')
                    ->state(fn (ServiceListing $record) => $record->removed_at ? 'Removed' : ($record->is_active ? 'Showing' : 'Off'))
                    ->badge()
                    ->color(fn (string $state) => ['Showing' => 'success', 'Removed' => 'danger'][$state] ?? 'gray'),
                Tables\Columns\TextColumn::make('updated_at')->dateTime()->sortable(),
            ])
            ->defaultSort('updated_at', 'desc')
            ->filters([
                Tables\Filters\Filter::make('showing')->label('Showing now')->query(fn (Builder $query) => $query->live()),
                Tables\Filters\Filter::make('removed')->query(fn (Builder $query) => $query->whereNotNull('removed_at')),
                Tables\Filters\SelectFilter::make('service')
                    ->options(ServiceCategories::labels())
                    ->query(fn (Builder $query, array $data) => $data['value'] ? $query->whereJsonContains('categories', $data['value']) : $query),
            ])
            ->actions([
                Tables\Actions\Action::make('remove')
                    ->icon('heroicon-o-eye-slash')
                    ->color('danger')
                    ->visible(fn (ServiceListing $record) => $record->removed_at === null)
                    ->form([Forms\Components\TextInput::make('reason')->label('Reason (the member will see it)')->maxLength(200)])
                    ->modalDescription('The listing disappears from the directory. The member is told and cannot put it back.')
                    ->action(function (ServiceListing $record, array $data) {
                        $record->takeDown(Auth::user(), $data['reason'] ?? null);
                        Notification::make()->title('Listing removed.')->success()->send();
                    }),
                Tables\Actions\Action::make('restore')
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->visible(fn (ServiceListing $record) => $record->removed_at !== null)
                    ->requiresConfirmation()
                    ->action(function (ServiceListing $record) {
                        $record->reinstate();
                        Notification::make()->title('Listing restored.')->success()->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListServiceListings::route('/')];
    }
}
