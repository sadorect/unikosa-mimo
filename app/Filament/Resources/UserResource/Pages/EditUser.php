<?php

namespace App\Filament\Resources\UserResource\Pages;

use App\Filament\Resources\UserResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    /**
     * Filament fills this form from the serialised record, which User keeps to
     * public fields. Add back exactly what the form edits; left out, those
     * inputs would load blank and saving would erase them. Whatever is listed
     * here reaches the browser, so never add secrets.
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $fields = [
            'name', 'email', 'phone', 'date_of_birth', 'gender', 'profession', 'bio',
            'graduating_set_id', 'house', 'chapter_id', 'country', 'city', 'status',
            'imported', 'account_claimed', 'imported_at', 'claimed_at',
        ];

        return array_merge($data, (clone $this->getRecord())->setVisible($fields)->setHidden([])->attributesToArray());
    }

    protected function getHeaderActions(): array
    {
        return [Actions\DeleteAction::make()];
    }
}
