{{-- New here through Google, Facebook…: email (when the provider doesn't vouch for it) → code → name + terms. ProviderSignupController. --}}
@extends('layouts.auth')
@section('title', $step === 'details' ? __('Create your account') : __('Confirm your email'))
@section('brand-lead', __('Continue to'))
@section('card')
  @if($step === 'email')
    <span class="sico" aria-hidden="true">@include('partials.icon', ['i' => 'mail', 'iconSize' => 22])</span>
    <div class="ttl">
      <h1>{{ __('Confirm your email') }}</h1>
      <p class="lede">{{ __(':provider doesn’t tell us if your email is confirmed, so we’ll send you a code. You only do this once.', ['provider' => $p['label']]) }}</p>
    </div>
    @include('partials.errors')
    <form class="stack" method="post" action="{{ route('signup.provider.email') }}">@csrf
      <div class="field"><label for="email">{{ __('Email') }}</label><input class="input" id="email" name="email" type="email" value="{{ $locked ? $p['provider_email'] : old('email', $p['email']) }}" autocomplete="email" maxlength="190" required @if($locked) readonly @else autofocus @endif>
        <span class="hint">{{ $locked ? __('This is the email on your :provider account. It has to match.', ['provider' => $p['label']]) : __('Already have an account? Use the email it’s under.') }}</span></div>
      <button class="btn-auth pri" type="submit">{{ __('Send me a code') }}</button>
    </form>
  @elseif($step === 'code')
    <span class="sico" aria-hidden="true">@include('partials.icon', ['i' => 'mail', 'iconSize' => 22])</span>
    <div class="ttl">
      <h1>{{ __('Check your email') }}</h1>
      <p class="lede">{{ __('We emailed a 6-digit code to :email.', ['email' => $p['email']]) }}</p>
    </div>
    @include('partials.errors')
    <form class="stack" method="post" action="{{ route('signup.provider.code') }}">@csrf
      <div class="field"><label for="code">{{ __('Code') }}</label><input class="input code" id="code" name="code" inputmode="numeric" maxlength="7" placeholder="123456" autocomplete="one-time-code" required autofocus></div>
      <button class="btn-auth pri" type="submit">{{ __('Continue') }}</button>
    </form>
    <div class="links center"><a href="{{ route('signup.provider', ['change' => 1]) }}">{{ $locked ? __('Send a new code') : __('Send a new code or use another email') }}</a></div>
  @elseif($refused || ! $mode)
    <div class="ttl"><h1>{{ __('You can’t sign up here') }}</h1></div>
    <div class="notice bad" role="alert">{{ $refused ?: __('Sign-up is closed. Ask your admin for an invite.') }}</div>
  @else
    <div class="ttl">
      <h1>{{ __('Create your account') }}</h1>
      <p class="lede">{{ $mode === 'app' ? __('You’ll use it to sign in to :app.', ['app' => $app->name]) : __('One account for every app that uses :brand.', ['brand' => $brand['name']]) }}</p>
    </div>
    @include('partials.errors')
    <form class="stack" method="post" action="{{ route('signup.provider') }}">@csrf
      <div class="field"><label for="name">{{ __('Your name') }}</label><input class="input" id="name" name="name" value="{{ old('name', $p['name']) }}" autocomplete="name" maxlength="120" required></div>
      <div class="field"><label for="email">{{ __('Email') }}</label><input class="input" id="email" type="email" value="{{ $p['email'] }}" readonly></div>
      <label class="check top"><input type="checkbox" name="terms" value="1" required> <span>{{ __('I agree to the') }} <a href="{{ route('terms') }}" target="_blank">{{ __('Terms') }}</a> {{ __('and') }} <a href="{{ route('privacy') }}" target="_blank">{{ __('Privacy policy') }}</a></span></label>
      <button class="btn-auth pri" type="submit">{{ __('Create account') }}</button>
      <p class="fine">{{ __('No password needed: you’ll sign in with :provider.', ['provider' => $p['label']]) }}@if($mode === 'account') {{ __('An account on its own doesn’t open any app. You get access when an organization invites you, or when your own organization is approved.') }}@endif</p>
    </form>
  @endif
  <div class="links center"><a href="{{ $p['back'] ? 'https://'.$p['back'].'/login' : route('login') }}">{{ __('I already have an account') }}</a></div>
@endsection
