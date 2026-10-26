<x-filament-panels::page>
    <p class="zx-activity-meta">
        {{ __('OpenAPI description:') }} <a href="{{ route('zanix.openapi') }}" target="_blank" class="zx-attachment-name">openapi.json</a>
        · {{ __('Create a token under your menu → API tokens.') }}
    </p>
    <div wire:ignore id="zx-api-docs" style="background:#fff;border-radius:12px;overflow:hidden"></div>
    <script src="https://cdn.jsdelivr.net/npm/redoc@2.4.0/bundles/redoc.standalone.js"></script>
    <script>
        Redoc.init(@js(route('zanix.openapi')), { hideDownloadButton: false, theme: { colors: { primary: { main: '#C8102E' } } } }, document.getElementById('zx-api-docs'));
    </script>
</x-filament-panels::page>
