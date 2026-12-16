<?php

namespace App\Filament\Resources\UserResource\Pages;

use App\Filament\Resources\UserResource;
use App\Support\JoinRoute;
use Filament\Resources\Pages\CreateRecord;

class CreateUser extends CreateRecord
{
    protected static string $resource = UserResource::class;

    protected function afterCreate(): void
    {
        if ($this->record->joined_via === null) {
            $this->record->forceFill(['joined_via' => JoinRoute::ADMIN])->saveQuietly();
        }
    }
}
