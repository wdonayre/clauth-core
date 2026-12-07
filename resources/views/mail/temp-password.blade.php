@extends('mail.layout')
@section('body')
<p style="margin:0 0 12px">Hi {{ $user->name }},</p>
<p style="margin:0 0 12px">{{ $by->name }} set a temporary password on your {{ $brand['account'] }} ({{ $user->email }}). They’ll give it to you directly — it’s never sent by email.</p>
<p style="margin:0 0 12px">When you sign in with it, you’ll choose your own password straight away. You were signed out of your devices.</p>
<p style="margin:0;font-size:14px">If you didn’t expect this, <a href="{{ route('password.request') }}">reset your password</a> and tell your admin.</p>
@endsection
