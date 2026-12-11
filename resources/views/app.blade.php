<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    @php($seo = \App\Support\Seo::forPage($page ?? []))
    <title data-inertia>{{ $seo['title'] }}</title>
    <meta data-inertia="description" name="description" content="{{ $seo['description'] }}">
    <meta data-inertia="robots" name="robots" content="{{ $seo['robots'] }}">
    <link data-inertia="canonical" rel="canonical" href="{{ $seo['canonical'] }}">
    <meta name="theme-color" content="{{ \App\Models\Setting::get('accent_color', '#F59E0B') }}">

    {{-- Link previews (WhatsApp, Facebook, X, LinkedIn) read these without running JavaScript. --}}
    <meta data-inertia="og:locale" property="og:locale" content="en_US">
    <meta data-inertia="og:site_name" property="og:site_name" content="{{ $seo['site'] }}">
    <meta data-inertia="og:type" property="og:type" content="{{ $seo['type'] }}">
    <meta data-inertia="og:title" property="og:title" content="{{ $seo['title'] }}">
    <meta data-inertia="og:description" property="og:description" content="{{ $seo['description'] }}">
    <meta data-inertia="og:url" property="og:url" content="{{ $seo['canonical'] }}">
    <meta data-inertia="og:image" property="og:image" content="{{ $seo['image'] }}">
    <meta data-inertia="og:image:alt" property="og:image:alt" content="{{ $seo['site'] }} logo">
    <meta data-inertia="twitter:card" name="twitter:card" content="summary_large_image">
    <meta data-inertia="twitter:title" name="twitter:title" content="{{ $seo['title'] }}">
    <meta data-inertia="twitter:description" name="twitter:description" content="{{ $seo['description'] }}">
    <meta data-inertia="twitter:image" name="twitter:image" content="{{ $seo['image'] }}">
    @foreach ($seo['jsonLd'] as $i => $ld)
        <script type="application/ld+json">{!! json_encode($ld, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) !!}</script>
    @endforeach

    <link rel="icon" href="{{ asset('favicon.ico') }}" sizes="any">
    <link rel="icon" type="image/png" sizes="32x32" href="{{ asset('icons/favicon-32.png') }}">
    <link rel="manifest" href="{{ route('manifest') }}">
    <link rel="apple-touch-icon" href="{{ asset('icons/apple-touch-icon.png') }}">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">
    <meta name="apple-mobile-web-app-title" content="{{ \App\Models\Setting::get('site_name', 'UNIKOSA') }}">
    <meta name="mobile-web-app-capable" content="yes">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    {{-- Apply dark mode before first paint to avoid a flash of the wrong theme. --}}
    <script>
        (function () {
            try {
                var pref = localStorage.getItem('theme_pref') || @json(\App\Models\Setting::get('theme_mode', 'light'));
                var dark = pref === 'dark' || (pref === 'auto' && matchMedia('(prefers-color-scheme: dark)').matches);
                if (dark) document.documentElement.classList.add('dark');
            } catch (e) {}
        })();
    </script>

    @routes
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @inertiaHead
</head>
<body class="font-sans antialiased bg-gray-50 dark:bg-gray-900">
    @inertia
</body>
</html>
