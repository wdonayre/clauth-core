@extends('layouts.auth')
@section('title', __('Choose your own password'))
@section('no-brand', true)
@php($min = (int) \App\Services\Settings::get('password_min_length'))
@section('card')
  <div class="ttl">
    <h1>{{ __('Choose your own password') }}</h1>
    <p class="lede">{{ __('You signed in with a temporary password an admin set for :email. Choose one only you know.', ['email' => $user->email]) }}</p>
  </div>
  @include('partials.errors')
  <form class="stack" method="post" action="{{ route('login.new-password') }}">
    @csrf
    <input type="hidden" name="email" value="{{ $user->email }}" autocomplete="username">
    <div class="field"><label for="password">{{ __('New password') }}</label>
      <input class="input" id="password" name="password" type="password" autocomplete="new-password" data-meter="#meter" data-min="{{ $min }}" data-min-rule="#rule-min" required autofocus>
      <div class="meter" aria-hidden="true"><span id="meter"></span></div></div>
    <ul class="rules">
      <li class="rule" id="rule-min">{{ __('At least :n characters', ['n' => $min]) }}</li>
      @if(\App\Services\Settings::get('breached_password_check'))<li class="rule">{{ __('Not found in known data breaches (we check when you save)') }}</li>@endif
    </ul>
    <div class="field"><label for="password_confirmation">{{ __('Type it again') }}</label>
      <input class="input" id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" required></div>
    <button class="btn-auth pri" type="submit">{{ __('Save and continue') }}</button>
  </form>
@endsection
