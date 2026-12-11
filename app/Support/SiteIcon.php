<?php

namespace App\Support;

use App\Models\Setting;
use Illuminate\Support\Facades\Storage;

/**
 * The small icon shown beside the site name in the header. Two admin settings
 * drive it: header_show_icon (on/off) and header_icon_source.
 */
class SiteIcon
{
    public const SOURCES = [
        'standard' => 'Standard UNIKOSA icon',
        'favicon' => 'Uploaded favicon',
        'logo' => 'Uploaded logo',
    ];

    public static function enabled(): bool
    {
        // On unless an admin switched it off.
        return Setting::get('header_show_icon', 'true') !== 'false';
    }

    public static function url(): ?string
    {
        if (! static::enabled()) {
            return null;
        }

        $source = (string) Setting::get('header_icon_source', 'standard');
        $key = ['favicon' => 'favicon_path', 'logo' => 'logo_path'][$source] ?? null;
        $path = $key ? Setting::get($key) : null;

        // An upload that is missing falls back to the standard icon rather than
        // leaving a broken image beside the name.
        if ($path && Storage::disk(config('filesystems.media_disk'))->exists($path)) {
            return Storage::disk(config('filesystems.media_disk'))->url($path);
        }

        return asset('icons/apple-touch-icon.png');
    }
}
