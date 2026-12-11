<?php

namespace App\Filament\Pages;

use Filament\Pages\Dashboard as BaseDashboard;
use Illuminate\Support\Facades\Auth;

class Dashboard extends BaseDashboard
{
    protected static ?string $title = 'Overview';

    public function getSubheading(): ?string
    {
        $name = Auth::user()?->name;

        return $name ? "Welcome back, {$name}. Here is how the alumni community is doing." : null;
    }

    public function getColumns(): int|string|array
    {
        return ['default' => 1, 'lg' => 2];
    }
}
