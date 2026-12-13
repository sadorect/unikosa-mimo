<?php
namespace App\Filament\Resources\BusinessListingResource\Pages;
use App\Filament\Resources\BusinessListingResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Auth;

class CreateBusinessListing extends CreateRecord
{
    protected static string $resource = BusinessListingResource::class;

    // The form has no owner field (user_id is NOT NULL); a listing made here belongs to whoever is logged in.
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['user_id'] ??= Auth::id();

        return $data;
    }
}
