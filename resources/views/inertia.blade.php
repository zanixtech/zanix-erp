{{-- The page the React screens (Inertia) start from (spec §3): Zanix favicons, fonts, loader and the user's language and direction. --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ \App\Models\Language::isRtl() ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    @include('zanix.head')
    @viteReactRefresh
    @vite(['resources/js/inertia/app.tsx'])
    @inertiaHead
</head>
<body class="zx-next">
    @include('zanix.page-loader')
    @inertia
</body>
</html>
