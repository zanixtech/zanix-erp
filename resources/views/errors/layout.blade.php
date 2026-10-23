<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ in_array(app()->getLocale(), config('zanix.rtl_locales'), true) ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title') · Zanix ERP</title>
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    <meta name="theme-color" content="{{ config('zanix.colors.red') }}">
    <style>
        :root { --red: {{ config('zanix.colors.red') }}; --ink: {{ config('zanix.colors.ink') }}; --muted: {{ config('zanix.colors.graphite') }}; --bg: {{ config('zanix.colors.paper') }}; --card: #fff; --line: {{ config('zanix.colors.orbit') }}; }
        @media (prefers-color-scheme: dark) { :root { --ink: #fff; --muted: #B8ACAF; --bg: {{ config('zanix.colors.ink') }}; --card: #262022; --line: #6A5D60; } }
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 16px; background: var(--bg); color: var(--ink); font: 16px/1.55 system-ui, -apple-system, "Segoe UI", Tahoma, sans-serif; }
        main { max-width: 560px; width: 100%; background: var(--card); border: 1px solid var(--line); border-radius: 14px; padding: 32px; }
        img { width: 48px; height: 48px; }
        h1 { font-size: 20px; margin: 16px 0 8px; }
        p { margin: 0 0 12px; color: var(--muted); }
        code { font: 600 15px ui-monospace, Menlo, Consolas, monospace; color: var(--red); user-select: all; }
    </style>
</head>
<body>
    <main>
        <img src="{{ asset('brand/zanix-mark-small-full-color.svg') }}" alt="Zanix">
        @yield('content')
    </main>
</body>
</html>
