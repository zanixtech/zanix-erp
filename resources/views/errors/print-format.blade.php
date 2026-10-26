@extends('errors.layout')

@section('title', __('This print format has an error'))

@section('content')
    <h1>{{ __('This print format has an error') }}</h1>
    <p>{{ $message }}</p>
    <p>{{ __('An administrator can fix it under Settings → Print formats, or print with the Standard format meanwhile.') }}</p>
@endsection
