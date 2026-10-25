@extends('website.layout')

@section('title', __('Your Zanix is ready'))

@section('content')
<section class="section">
    <div class="container narrow center">
        <h1>{{ __('Your Zanix is ready') }}</h1>
        <p class="lead">{{ __(':company is at :address. Sign in with your email and password; your free trial runs until :date.', ['company' => $tenant->name, 'address' => $tenant->subdomain().'.'.config('zanix.domain'), 'date' => $tenant->trial_ends_at?->toDateString()]) }}</p>
        <a href="{{ $tenant->url('login') }}" class="btn">{{ __('Sign in to my Zanix') }}</a>
        <p class="fine">{{ __('Bookmark the address. The Learning Hub (the ? button on every screen) explains each part.') }}</p>
    </div>
</section>
@endsection
