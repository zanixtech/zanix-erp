<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ \App\Models\Language::directionOf(app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'Zanix ERP')</title>
    <meta name="description" content="{{ __('Zanix ERP: accounting, stock, selling, buying, point of sale and CRM for businesses in Kurdistan and Iraq, in Kurdish, Arabic and English.') }}">
    <link rel="icon" href="{{ asset('favicon.svg') }}">
    <link rel="stylesheet" href="{{ asset('css/website.css') }}?v={{ @filemtime(public_path('css/website.css')) }}">
</head>
<body>
<header class="site-header">
    <div class="container header-row">
        <a href="{{ route('home') }}" class="brand"><img src="{{ asset('brand/zanix-mark-small-full-color.svg') }}" alt="" width="28" height="28"><span>Zanix ERP</span></a>
        <nav class="nav">
            <a href="{{ route('home') }}#features">{{ __('Features') }}</a>
            <a href="{{ route('home') }}#pricing">{{ __('Pricing') }}</a>
            <a href="{{ route('learn') }}">{{ __('Learning Hub') }}</a>
            @isset($demo)@if ($demo)<a href="{{ $demo }}">{{ __('Try demo') }}</a>@endif @endisset
            <a href="{{ route('signup') }}" class="btn btn-small">{{ __('Start free trial') }}</a>
        </nav>
        <div class="langs">
            @foreach (\App\Models\Language::enabled() as $language)
                <a href="?lang={{ $language->code }}" @class(['on' => $language->code === app()->getLocale()])>{{ $language->native_name }}</a>
            @endforeach
        </div>
    </div>
</header>
<main>@yield('content')</main>
<footer class="site-footer">
    <div class="container footer-row">
        <span>© {{ date('Y') }} Zanix Technologies</span>
        <span>
            <a href="{{ route('learn') }}">{{ __('Learning Hub') }}</a> ·
            <a href="{{ route('terms') }}">{{ __('Terms') }}</a> ·
            <a href="{{ route('privacy') }}">{{ __('Privacy') }}</a> ·
            <a href="{{ route('signup') }}">{{ __('Sign up') }}</a>
        </span>
    </div>
</footer>
</body>
</html>
