<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ in_array(app()->getLocale(), ['ckb', 'ar'], true) ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('Customer portal') }}</title>
    <link rel="icon" href="{{ asset('favicon.svg') }}">
    <style>
        body { font-family: system-ui, -apple-system, 'Segoe UI', Tahoma, sans-serif; background: #F7F5F5; color: #1C1517; margin: 0; padding: 16px; }
        main { max-width: 420px; margin: 10vh auto 0; background: #fff; border-radius: 12px; padding: 28px; box-shadow: 0 1px 3px rgba(0,0,0,.08); }
        h1 { font-size: 20px; margin: 0 0 8px; }
        label { display: block; margin: 16px 0 6px; font-size: 14px; }
        input { width: 100%; box-sizing: border-box; padding: 10px; border: 1px solid #D6D0D1; border-radius: 8px; font: inherit; }
        button { margin-top: 20px; width: 100%; padding: 11px; background: #C8102E; color: #fff; border: 0; border-radius: 8px; font: inherit; cursor: pointer; }
        .error { color: #B00020; font-size: 14px; margin-top: 6px; }
        p { line-height: 1.5; }
    </style>
</head>
<body>
<main>
    @if (! $user)
        <h1>{{ __('This link has expired') }}</h1>
        <p>{{ __('Invitation links work once, for 7 days. Ask the company to invite you again.') }}</p>
    @else
        <h1>{{ __('Welcome, :name', ['name' => $user->name]) }}</h1>
        <p>{{ __('Choose a password to see your invoices. You will sign in with :email.', ['email' => $user->email]) }}</p>
        <form method="post">
            @csrf
            <label for="password">{{ __('Password (at least 10 characters)') }}</label>
            <input id="password" name="password" type="password" autocomplete="new-password" required>
            <label for="password_confirmation">{{ __('Password again') }}</label>
            <input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" required>
            @error('password')<div class="error">{{ $message }}</div>@enderror
            <button type="submit">{{ __('Save and open my invoices') }}</button>
        </form>
    @endif
</main>
</body>
</html>
