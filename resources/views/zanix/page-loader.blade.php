{{-- First-paint page loader (spec §4.14). The loader kit hides it once the page has loaded. --}}
<div class="zx zx-page" id="zx-page" role="status" aria-live="polite">
    <div class="zx-stack">
        @include('zanix.mark', ['size' => 140, 'intro' => true])
        <p class="zx-label zx-intro-label" @if (in_array(app()->getLocale(), config('zanix.rtl_locales'), true)) dir="rtl" @endif>{{ __('Loading') }}<span class="zx-dots" aria-hidden="true"><i>.</i><i>.</i><i>.</i></span></p>
    </div>
</div>
