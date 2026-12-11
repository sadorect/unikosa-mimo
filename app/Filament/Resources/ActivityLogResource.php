<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ActivityLogResource\Pages;
use Filament\Forms;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Spatie\Activitylog\Models\Activity;

/**
 * The internal record of sensitive actions (role changes, sign-in-as, profile
 * claims, loan transitions). Super admins only, and read only: a log that can
 * be edited is not much of a log.
 */
class ActivityLogResource extends Resource
{
    protected static ?string $model = Activity::class;
    protected static ?string $navigationIcon = 'heroicon-o-clipboard-document-list';
    protected static ?string $navigationGroup = 'Settings';
    protected static ?string $navigationLabel = 'Audit Log';
    protected static ?string $modelLabel = 'log entry';
    protected static ?string $pluralModelLabel = 'audit log';
    protected static ?string $slug = 'audit-log';
    protected static ?int $navigationSort = 53;

    /** Property names that never appear on screen, whatever was logged. */
    private const REDACTED = ['password', 'password_confirmation', 'token', 'remember_token', 'secret', 'two_factor_secret', 'two_factor_recovery_codes'];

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

    /** The logged properties as readable lines, with secrets removed. */
    public static function describeProperties(Activity $record): array
    {
        $flatten = function (array $data, string $prefix = '') use (&$flatten): array {
            $lines = [];
            foreach ($data as $key => $value) {
                $label = $prefix === '' ? (string) $key : $prefix.' › '.$key;

                if (in_array(strtolower((string) $key), self::REDACTED, true)) {
                    $lines[$label] = '(hidden)';
                } elseif (is_array($value)) {
                    $lines += $value === [] ? [$label => '—'] : $flatten($value, $label);
                } else {
                    $lines[$label] = is_bool($value) ? ($value ? 'yes' : 'no') : (string) ($value ?? '—');
                }
            }

            return $lines;
        };

        return $flatten($record->properties?->toArray() ?? []);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['causer', 'subject']))
            ->columns([
                Tables\Columns\TextColumn::make('created_at')->label('When')->dateTime()->sortable(),
                Tables\Columns\TextColumn::make('log_name')->label('Area')->badge()->sortable(),
                Tables\Columns\TextColumn::make('description')->label('What happened')->wrap()->searchable(),
                Tables\Columns\TextColumn::make('causer.name')->label('By')->placeholder('System')
                    ->description(fn (Activity $record) => $record->causer?->email),
                Tables\Columns\TextColumn::make('subject')->label('About')
                    ->state(fn (Activity $record) => $record->subject?->name
                        ?? $record->subject?->title
                        ?? ($record->subject_type ? class_basename($record->subject_type).' #'.$record->subject_id : null))
                    ->placeholder('—'),
            ])
            ->defaultSort('id', 'desc')
            ->filters([
                Tables\Filters\SelectFilter::make('log_name')->label('Area')
                    ->options(fn () => Activity::query()->whereNotNull('log_name')->distinct()->orderBy('log_name')->pluck('log_name', 'log_name')->all()),
                Tables\Filters\SelectFilter::make('causer_id')->label('Done by')
                    ->options(fn () => \App\Models\User::query()
                        ->whereIn('id', Activity::query()->whereNotNull('causer_id')->select('causer_id'))
                        ->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable(),
                Tables\Filters\Filter::make('period')
                    ->form([Forms\Components\DatePicker::make('from'), Forms\Components\DatePicker::make('until')])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['from'] ?? null, fn (Builder $q, $date) => $q->whereDate('created_at', '>=', $date))
                        ->when($data['until'] ?? null, fn (Builder $q, $date) => $q->whereDate('created_at', '<=', $date))),
            ])
            ->actions([
                Tables\Actions\Action::make('details')
                    ->label('Details')
                    ->icon('heroicon-o-eye')
                    ->modalHeading(fn (Activity $record) => $record->description)
                    ->modalContent(fn (Activity $record) => view('filament.activity-details', [
                        'record' => $record,
                        'lines' => static::describeProperties($record),
                    ]))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close'),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListActivityLogs::route('/')];
    }
}
