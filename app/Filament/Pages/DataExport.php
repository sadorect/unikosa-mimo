<?php

namespace App\Filament\Pages;

use App\Exports\UserExport;
use App\Filament\Concerns\SuperAdminOnlyPage;
use Filament\Forms;
use Filament\Pages\Page;
use Filament\Notifications\Notification;
use Maatwebsite\Excel\Facades\Excel;

class DataExport extends Page
{
    use SuperAdminOnlyPage;


    protected static ?string $navigationIcon = 'heroicon-o-arrow-down-tray';
    protected static ?string $navigationGroup = 'Management';
    protected static ?int $navigationSort = 6;
    protected static ?string $title = 'Data Export';
    protected static string $view = 'filament.pages.data-export';

    public function exportUsers()
    {
        $this->requireSuperAdmin();
        return Excel::download(new UserExport, 'unikosa_users_' . now()->format('Y-m-d') . '.xlsx');
    }
}
