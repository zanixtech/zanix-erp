{{-- Zanix favicons, theme colour and loader settings (spec §4.14). --}}
<link rel="icon" href="{{ asset('favicon.ico') }}" sizes="any">
<link rel="apple-touch-icon" href="{{ asset('apple-touch-icon.png') }}">
<link rel="manifest" href="{{ asset('site.webmanifest') }}">
<meta name="theme-color" content="{{ config('zanix.colors.red') }}">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=IBM+Plex+Mono:wght@500&display=swap">
@include('zanix.rtl-font')
<script>
    window.Zanix = {
        loadingLabel: @js(__('Loading')),
        @if (tenancy()->initialized && auth('web')->check())
            idleMinutes: @js(\App\Security\SecuritySettings::current()->idleTimeoutMinutes),
            heartbeatUrl: @js(route('zanix.heartbeat')),
        @endif
    };
</script>
