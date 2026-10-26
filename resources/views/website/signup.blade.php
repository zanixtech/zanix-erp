@extends('website.layout')

@section('title', __('Start your free trial · Zanix ERP'))

@section('content')
<section class="section">
    <div class="container narrow">
        <h1>{{ __('Start your 14-day free trial') }}</h1>
        <p class="lead">{{ __('Your Zanix is made right away on its own address. No card needed.') }}</p>
        @if ($errors->any())
            <div class="alert" role="alert">@foreach ($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>
        @endif
        <form method="post" action="{{ route('signup.store') }}" class="form" onsubmit="this.querySelector('button[type=submit]').disabled = true; this.querySelector('button[type=submit]').textContent = @js(__('Making your Zanix…'));">
            @csrf
            <input type="hidden" name="started" value="{{ $started }}">
            <div class="hp" aria-hidden="true"><label>Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
            <label>{{ __('Company name') }}<input type="text" name="company" value="{{ old('company') }}" required maxlength="140" autocomplete="organization"></label>
            <label>{{ __('Your address') }}
                <span class="address"><input type="text" name="subdomain" value="{{ old('subdomain') }}" required maxlength="40" pattern="[a-z0-9]([a-z0-9-]*[a-z0-9])?" dir="ltr" autocapitalize="off" spellcheck="false"><span dir="ltr">.{{ config('zanix.domain') }}</span></span>
                <small>{{ __('Lowercase letters, digits and dashes, e.g. your company name.') }}</small>
            </label>
            <div class="two">
                <label>{{ __('Your full name') }}<input type="text" name="name" value="{{ old('name') }}" required maxlength="140" autocomplete="name"></label>
                <label>{{ __('Phone') }}<input type="tel" name="phone" value="{{ old('phone') }}" required maxlength="40" dir="ltr" autocomplete="tel"></label>
            </div>
            <label>{{ __('Email (you sign in with it)') }}<input type="email" name="email" value="{{ old('email') }}" required maxlength="190" dir="ltr" autocomplete="email"></label>
            <div class="two">
                <label>{{ __('Password (at least 10 characters)') }}<input type="password" name="password" required minlength="10" autocomplete="new-password"></label>
                <label>{{ __('Password again') }}<input type="password" name="password_confirmation" required minlength="10" autocomplete="new-password"></label>
            </div>
            <fieldset class="charts">
                <legend>{{ __('Chart of accounts') }}</legend>
                @foreach ($charts as $key => $chart)
                    <label class="chart-option"><input type="radio" name="chart" value="{{ $key }}" @checked(old('chart', array_key_first($charts)) === $key)>
                        <span><strong>{{ $chart['name'] }}</strong><small>{{ $chart['help'] }}</small></span></label>
                @endforeach
                <small>{{ __('You can add or rename accounts later.') }}</small>
            </fieldset>
            <div class="two">
                <label>{{ __('Main currency') }}<select name="currency">@foreach ($currencies as $code)<option value="{{ $code }}" @selected(old('currency', 'IQD') === $code)>{{ $code }}</option>@endforeach</select></label>
                @if ($plans->isNotEmpty())
                    <label>{{ __('Plan') }}<select name="plan_id"><option value="">{{ __('Decide later') }}</option>@foreach ($plans as $plan)<option value="{{ $plan->id }}" @selected((int) old('plan_id', $chosen) === $plan->id)>{{ $plan->name }}</option>@endforeach</select></label>
                @endif
            </div>
            <label class="agree">
                <input type="checkbox" name="agree" value="1" required @checked(old('agree'))>
                <span>{!! __('I agree to the <a href=":terms" target="_blank">Terms of Service</a> and the <a href=":privacy" target="_blank">Privacy Policy</a>.', ['terms' => route('terms'), 'privacy' => route('privacy')]) !!}</span>
            </label>
            <button type="submit" class="btn btn-block">{{ __('Make my Zanix') }}</button>
        </form>
    </div>
</section>
@endsection
