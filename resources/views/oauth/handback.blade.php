@extends('oauth._layout', ['title' => __('oauth.handback_title')])

@push('head')
    <meta name="referrer" content="no-referrer">
    <meta http-equiv="refresh" content="0;url={{ $target }}">
@endpush

@section('content')
    <h1>{{ __('oauth.handback_title') }}</h1>
    <p>{{ __('oauth.handback_body', ['host' => $host]) }}</p>
    <p><a href="{{ $target }}" rel="noreferrer" data-redirect="{{ $target }}" data-testid="oauth-handback">{{ __('oauth.handback_link', ['host' => $host]) }}</a></p>
@endsection
