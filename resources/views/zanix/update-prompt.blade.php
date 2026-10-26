{{-- A published release for this company (spec §4.8): shown to administrators after sign-in until they update or choose "Later". --}}
<div x-data="{ open: true }" x-show="open" x-cloak class="zx-update" role="dialog" aria-modal="true" aria-labelledby="zx-update-title">
    <div class="zx-update-box">
        <h2 id="zx-update-title">{{ __('Zanix :version is ready', ['version' => $release->version]) }}</h2>
        @if ($waiting->count() > 1)
            <p class="zx-update-behind">{{ __('You\'re on :current. :count updates are waiting (:versions); updating installs them all at once.', [
                'current' => tenant()->app_version ?: '—', 'count' => $waiting->count(), 'versions' => $waiting->pluck('version')->implode(', ')]) }}</p>
        @endif
        @if ($mandatory)
            <p class="zx-update-required">{{ $deadline
                ? __('This update is required. If you don\'t update before :date, it is applied automatically then.', ['date' => $deadline->timezone(config('app.timezone'))->format('Y-m-d H:i')])
                : __('This update is required.') }}</p>
        @endif
        @include('zanix.release-notes', ['waiting' => $waiting])
        <p class="zx-update-how">{{ __('Updating takes a minute or two. A full backup is taken first; everyone in your company sees a short "being updated" page meanwhile. If anything goes wrong, your data is put back as it was.') }}</p>
        <div class="zx-update-actions">
            <form method="post" action="{{ route('zanix.update.later', ['subdomain' => tenant()->subdomain()]) }}">@csrf
                <button type="submit" class="zx-update-later">{{ __('Later') }}</button></form>
            <form method="post" action="{{ route('zanix.update', ['subdomain' => tenant()->subdomain()]) }}">@csrf
                <button type="submit" class="zx-update-now">{{ __('Update now') }}</button></form>
        </div>
    </div>
</div>
<style>
.zx-update{position:fixed;inset:0;z-index:60;background:rgb(0 0 0/.45);display:grid;place-items:center;padding:16px}
.zx-update-box{background:#fff;color:#1C1517;border-radius:14px;padding:24px;width:min(560px,100%);max-height:85vh;overflow:auto;display:flex;flex-direction:column;gap:12px}
.dark .zx-update-box{background:#18181b;color:#f4f4f5}
.zx-update-box h2{font-size:1.25rem;font-weight:700;margin:0}
.zx-update-required{background:rgb(200 16 46/.1);color:#9B0D23;padding:10px 12px;border-radius:8px;font-weight:500;margin:0}
.dark .zx-update-required{color:#fda4af}
.zx-update-notes{border:1px solid rgb(0 0 0/.1);border-radius:8px;padding:12px 14px;line-height:1.6}
.zx-update-notes ul{list-style:disc;padding-inline-start:1.25rem}.zx-update-notes h1,.zx-update-notes h2,.zx-update-notes h3{font-weight:600;margin:.5em 0 .25em}
.zx-update-behind{margin:0;font-weight:500}
.zx-update-notes h3.zx-update-version{font-size:.95rem;margin-top:0}
.zx-update-notes+.zx-update-notes{margin-top:-4px}
.zx-update-how{font-size:.9rem;opacity:.75;margin:0}
.zx-update-actions{display:flex;justify-content:flex-end;gap:8px}
.zx-update-actions button{padding:9px 16px;border-radius:8px;font-weight:600;cursor:pointer;border:1px solid rgb(0 0 0/.12)}
.zx-update-now{background:var(--primary-600,#C8102E);color:#fff;border-color:transparent!important}
.zx-update-later{background:transparent;color:inherit}
</style>
