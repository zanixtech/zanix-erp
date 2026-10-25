<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ in_array(app()->getLocale(), ['ckb', 'ar'], true) ? 'rtl' : 'ltr' }}">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta http-equiv="refresh" content="5"><title>Zanix ERP</title><link rel="icon" href="{{ asset('favicon.svg') }}">
<style>body{font-family:system-ui,-apple-system,'Segoe UI',Tahoma,sans-serif;background:#F7F5F5;color:#1C1517;margin:0;padding:16px}main{max-width:460px;margin:15vh auto 0;background:#fff;border-radius:12px;padding:28px;box-shadow:0 1px 3px rgba(0,0,0,.08)}h1{font-size:20px;margin:0 0 10px;color:#C8102E}p{line-height:1.6}</style></head>
<body><main role="status" aria-live="polite"><h1>{{ __('Zanix is being updated') }}</h1>
<p>{{ __('Your company is moving to Zanix :version. This usually takes a minute or two; this page opens Zanix again by itself when it is done. Nothing you saved is lost.', ['version' => $version]) }}</p></main></body>
</html>
