@extends('layouts.auth')
@section('title', __('Delete your data'))
@section('wide', true)
@section('no-brand', true)
@section('card')
  @php($support = \App\Services\Settings::get('support_email'))
  <div class="ttl"><span class="eyebrow">Clauth</span><h1>{{ __('Delete your data') }}</h1></div>
  @if($done)
    <div class="notice ok" role="status"><b>{{ __('Done.') }}</b> {{ __('Your Facebook data was deleted from Clauth on :date.', ['date' => $done->at->format('j F Y')]) }} {{ __('Reference:') }} <code>{{ $ref }}</code></div>
  @elseif($ref !== '')
    <div class="notice bad" role="alert">{{ __('We can’t find that reference. Check the link, or write to us.') }}</div>
  @endif
  <div class="legal">
    <h2>Remove only Google or Facebook</h2>
    <p>Sign in, open <a href="{{ \App\Services\Domains::mainUrl('account') }}">My account</a> and press <b>Unlink</b> next to Google or Facebook. That deletes what we got from them to recognise you: your ID and email there. Your Clauth account stays; use “Forgot password?” to sign in with a password instead.</p>
    <p>You can also do it from Facebook: Settings › Apps and websites › Clauth › Remove, and ask for your data to be deleted.</p>
    <h2>Delete your whole account</h2>
    <p>Write to <a href="mailto:{{ $support }}">{{ $support }}</a> from the email your account is under. We delete your account, its links to Google or Facebook, and your access to apps. Security records are kept for up to one year and encrypted backups for up to 30 days, then they go too.</p>
    <p>If an organization gave you your account, we’ll pass your request to it. Apps you signed in to keep their own records, so ask them as well.</p>
  </div>
  <a class="btn-auth sec noprint" href="{{ route('privacy') }}">{{ __('Privacy policy') }}</a>
@endsection
