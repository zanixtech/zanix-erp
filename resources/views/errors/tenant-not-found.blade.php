@extends('errors.layout')

@section('title', __('Company not found'))

@section('content')
    <h1>{{ __('Company not found') }}</h1>
    <p>{{ $message }}</p>
@endsection
