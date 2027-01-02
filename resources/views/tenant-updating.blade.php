<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ in_array(app()->getLocale(), ['ckb', 'ar'], true) ? 'rtl' : 'ltr' }}">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><noscript><meta http-equiv="refresh" content="5"></noscript><title>Zanix ERP</title><link rel="icon" href="{{ asset('favicon.svg') }}">
<style>
*{box-sizing:border-box}
body{font-family:system-ui,-apple-system,'Segoe UI',Tahoma,sans-serif;background:#F6F5F4;color:#1F1A1B;margin:0;padding:16px;min-height:100vh;display:flex;align-items:center;justify-content:center;font-size:15px;line-height:1.5}
main{width:100%;max-width:520px;background:#fff;border:1px solid #E6E1E0;border-radius:18px;padding:32px}
img{display:block;width:44px;height:44px;margin-bottom:20px}
h1{font-size:24px;line-height:1.25;font-weight:600;margin:0 0 8px}
p{margin:0;color:#655D5E}
.now{display:flex;justify-content:space-between;align-items:baseline;gap:16px;margin:28px 0 10px;font-weight:600}
.now bdi{font-size:22px;font-variant-numeric:tabular-nums}
.bar{height:12px;border-radius:99px;background:#EBE7E6;overflow:hidden}
.fill{position:relative;height:100%;border-radius:99px;background:linear-gradient(90deg,#5E0B1B,#C8102F);transition:width 2s linear;overflow:hidden}
[dir=rtl] .fill{background:linear-gradient(270deg,#5E0B1B,#C8102F)}
.fill::after{content:'';position:absolute;inset:0;background:linear-gradient(90deg,transparent,rgba(255,255,255,.45),transparent);animation:shine 1.8s linear infinite}
@keyframes shine{from{transform:translateX(-100%)}to{transform:translateX(100%)}}
ol{list-style:none;margin:24px 0 0;padding:20px 0 0;border-top:1px solid #E6E1E0;display:grid;gap:12px}
li{display:flex;align-items:center;gap:12px;color:#655D5E}
li i{flex:none;width:22px;height:22px;border-radius:50%;border:2px solid #CFC8C7;display:grid;place-items:center}
li[data-state=now]{color:#1F1A1B;font-weight:600}
li[data-state=now] i{border-color:#EBE7E6;border-top-color:#C8102F;animation:turn 1s linear infinite}
li[data-state=done]{color:#1F1A1B}
li[data-state=done] i{border-color:#1F5C38;background:#1F5C38}
li[data-state=done] i::after{content:'';width:5px;height:9px;margin-top:-2px;border:solid #fff;border-width:0 2px 2px 0;transform:rotate(45deg)}
@keyframes turn{to{transform:rotate(1turn)}}
@media (max-width:480px){main{padding:24px 20px}}
@media (prefers-reduced-motion:reduce){.fill{transition:none}.fill::after,li[data-state=now] i{animation:none}li[data-state=now] i{border-color:#C8102F}}
</style></head>
<body><main>
<img src="{{ asset('favicon.svg') }}" alt="">
<h1>{{ __('Zanix is being updated') }}</h1>
@if ($version)
<p>{{ __('Your company is moving to Zanix :version. This usually takes a minute or two; this page opens Zanix again by itself when it is done. Nothing you saved is lost.', ['version' => $version]) }}</p>
@endif
<div class="now"><span id="step" role="status">{{ $progress['message'] }}</span><bdi dir="ltr"><span id="percent">{{ $progress['percent'] }}</span>%</bdi></div>
<div class="bar" id="bar" role="progressbar" aria-label="{{ __('Zanix is being updated') }}" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $progress['percent'] }}"><div class="fill" id="fill" style="width:{{ $progress['percent'] }}%"></div></div>
<ol id="steps">
@foreach ($progress['steps'] as $step)
<li data-state="{{ $step['state'] }}"@if ($step['state'] === 'now') aria-current="step"@endif><i aria-hidden="true"></i><span>{{ $step['label'] }}</span></li>
@endforeach
</ol>
</main>
<script>
(function () {
    var at = function (id) { return document.getElementById(id); };
    var shown = {{ $progress['percent'] }};
    var show = function (p) {
        shown = Math.max(shown, p.percent); // never backwards
        at('percent').textContent = shown;
        at('fill').style.width = shown + '%';
        at('bar').setAttribute('aria-valuenow', shown);
        if (at('step').textContent !== p.message) at('step').textContent = p.message;
        [].forEach.call(at('steps').children, function (li, i) {
            if (!p.steps[i]) return;
            li.dataset.state = p.steps[i].state;
            p.steps[i].state === 'now' ? li.setAttribute('aria-current', 'step') : li.removeAttribute('aria-current');
        });
    };
    var open = function () {
        show({ percent: 100, message: @json(__('Done. Opening Zanix…')), steps: [].map.call(at('steps').children, function () { return { state: 'done' }; }) });
        setTimeout(function () { location.reload(); }, 900);
    };
    // The page is served while the company is paused; any other answer means Zanix is open again.
    var ask = function () {
        fetch(@json(url('/'.App\Updates\HealthCheck::SIGN_IN)), { headers: { Accept: 'application/json' }, redirect: 'manual', cache: 'no-store' })
            .then(function (r) { if (r.status > 503 || r.status === 500 || r.status === 502) throw r; return r.status === 503 ? r.json().catch(function () { return {}; }) : null; })
            .then(function (answer) {
                if (!answer) return open();
                if (answer.progress) show(answer.progress);
                setTimeout(ask, 2000);
            })
            .catch(function () { setTimeout(ask, 4000); }); // the connection dropped: ask again
    };
    setTimeout(ask, 1500);
})();
</script>
</body>
</html>
