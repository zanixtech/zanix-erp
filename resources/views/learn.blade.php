<!DOCTYPE html>
<html lang="{{ $locale }}" dir="{{ \App\Models\Language::directionOf($locale) }}">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $page['title'] }} · {{ __('Zanix ERP Learning Hub') }}</title>
    <link rel="icon" href="{{ asset('favicon.svg') }}">
    <style>
        :root { --red: #C8102E; --ink: #1C1517; --soft: #F7F5F5; --line: rgba(0,0,0,.1); }
        @media (prefers-color-scheme: dark) { :root { --ink: #EDE7E8; --soft: #161213; --line: rgba(255,255,255,.12); } }
        * { box-sizing: border-box; }
        body { margin: 0; font-family: system-ui, -apple-system, 'Segoe UI', Tahoma, sans-serif; color: var(--ink); background: var(--soft); line-height: 1.7; }
        header { display: flex; justify-content: space-between; align-items: center; gap: 12px; padding: 14px 16px; border-bottom: 1px solid var(--line); flex-wrap: wrap; }
        header a { color: inherit; text-decoration: none; font-weight: 700; }
        .langs a { margin-inline-start: 10px; font-weight: 500; opacity: .7; } .langs a.on { color: var(--red); opacity: 1; }
        .wrap { display: grid; grid-template-columns: 240px minmax(0, 1fr); gap: 32px; max-width: 1100px; margin: 0 auto; padding: 24px 16px; }
        @media (max-width: 800px) { .wrap { grid-template-columns: 1fr; } nav { order: 2; } }
        nav a { display: block; padding: 4px 8px; border-radius: 6px; color: inherit; text-decoration: none; font-size: .9rem; } nav a.on { background: var(--line); }
        nav .m { margin-top: 12px; font-size: .75rem; text-transform: uppercase; opacity: .6; padding: 0 8px; }
        article { max-width: 760px; } h1 { font-size: 1.8rem; margin: 0 0 .4em; } h2 { font-size: 1.2rem; margin-top: 1.6em; }
        table { border-collapse: collapse; width: 100%; } th, td { border: 1px solid var(--line); padding: 6px 10px; text-align: start; }
        .note { padding: 10px 14px; border-radius: 10px; background: rgba(183,121,31,.14); }
        .video { position: relative; padding-top: 56.25%; border-radius: 12px; overflow: hidden; background: #000; margin-bottom: 16px; } .video iframe { position: absolute; inset: 0; width: 100%; height: 100%; border: 0; }
        code { background: var(--line); padding: 1px 5px; border-radius: 4px; }
    </style>
</head>
<body>
<header>
    <a href="{{ route('learn', ['lang' => $locale]) }}">Zanix ERP · {{ __('Learning Hub') }}</a>
    <span class="langs">@foreach ($languages as $code => $name)<a href="{{ route('learn.page', ['page' => $page['slug'], 'lang' => $code]) }}" @class(['on' => $code === $locale])>{{ $name }}</a>@endforeach</span>
</header>
<div class="wrap">
    <nav>
        @foreach ($contents as $module => $pages)
            <div class="m">{{ \App\Models\DocType::moduleLabel($module === 'core' ? 'zanix' : $module) }}</div>
            @foreach ($pages as $item)<a href="{{ route('learn.page', ['page' => $item['slug'], 'lang' => $locale]) }}" @class(['on' => $item['slug'] === $page['slug']])>{{ $item['title'] }}</a>@endforeach
        @endforeach
    </nav>
    <article dir="{{ \App\Models\Language::directionOf($page['locale']) }}">
        <h1>{{ $page['title'] }}</h1>
        @if ($page['note'])<p class="note">{{ $page['note'] }}</p>@endif
        @if ($page['video'])<div class="video"><iframe src="{{ $page['video'] }}" title="{{ $page['title'] }}" allow="encrypted-media; picture-in-picture" allowfullscreen loading="lazy"></iframe></div>@endif
        {!! $page['html'] !!}
    </article>
</div>
</body>
</html>
