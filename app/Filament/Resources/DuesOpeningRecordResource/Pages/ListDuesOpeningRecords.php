<?php

namespace App\Filament\Resources\DuesOpeningRecordResource\Pages;

use App\Filament\Resources\DuesOpeningRecordResource;
use Filament\Resources\Pages\ListRecords;

class ListDuesOpeningRecords extends ListRecords
{
    protected static string $resource = DuesOpeningRecordResource::class;

    public function getSubheading(): ?string
    {
        return 'The association\'s dues list as received (amounts owed at the end of 2023). Linking a name to a member sets their balance to that figure; later years are added on top.';
    }
}
