{{-- Arabic-script font for Kurdish (Sorani) and Arabic; Inter has no Arabic letters. --}}
@if (\App\Models\Language::isRtl())
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Noto+Sans+Arabic:wght@400;500;600;700&display=swap">
    <style>
        html[dir="rtl"] { --font-family: 'Noto Sans Arabic', 'Inter', system-ui, sans-serif; }
        html[dir="rtl"] body, html[dir="rtl"] .fi-body { font-family: var(--font-family); }
    </style>
@endif
