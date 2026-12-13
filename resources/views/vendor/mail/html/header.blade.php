@props(['url'])
@php
    // The logo from Admin › Site Settings, with the site name under it. The name
    // alone is shown when no logo is set, and is the image's alt text when a
    // mail app blocks images.
    try {
        $siteName = \App\Models\Setting::get('site_name') ?: config('app.name');
        $logoPath = \App\Models\Setting::get('logo_path');
        $logoUrl = $logoPath ? \Illuminate\Support\Facades\Storage::disk(config('filesystems.media_disk'))->url($logoPath) : null;
    } catch (\Throwable $e) {
        $siteName = config('app.name');
        $logoUrl = null;
    }
@endphp
<tr>
<td class="header">
<a href="{{ $url }}" style="display: inline-block; text-decoration: none;">
@if ($logoUrl)
<img src="{{ $logoUrl }}" alt="{{ $siteName }}" height="72" style="display: block; height: 72px; max-height: 72px; width: auto; margin: 0 auto 8px; border: 0;">
@endif
<span style="display: block;">{{ $siteName }}</span>
</a>
</td>
</tr>
