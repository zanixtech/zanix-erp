@extends('errors.layout')

@section('title', __('Unexpected error'))

@section('content')
    <h1>{{ __('Unexpected error') }}</h1>
    <p>{{ $message }}</p>
    <p>{{ __('Reference code') }}: <code>{{ $reference }}</code></p>
@endsection
