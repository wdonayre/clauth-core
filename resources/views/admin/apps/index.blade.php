@extends('layouts.console')
@section('title', 'Apps')
@push('head')<link rel="stylesheet" href="/css/pages/apps.css?v={{ filemtime(public_path('css/pages/apps.css')) }}">@endpush
@section('content')
<header class="head">
  <div><h1>Apps</h1><p>Everything that signs people in through Clauth.</p></div>
  <div class="actions"><button class="btn pri" type="button" data-open-dialog="#connect">@include('partials.icon', ['i' => 'plus', 'iconSize' => 16])Connect an app</button></div>
</header>

@if($all->count() > 3 || $q !== '' || $status !== '')
<form class="toolbar" method="get" action="{{ route('admin.apps.index') }}" role="search" data-app-filter>
  <label class="searchin">
    <span class="sr-only">Search apps</span>
    @include('partials.icon', ['i' => 'search', 'iconSize' => 16])
    <input class="in" type="search" name="q" value="{{ $q }}" placeholder="Search apps by name or key" autocomplete="off" data-app-search>
  </label>
  @if($status !== '')<input type="hidden" name="status" value="{{ $status }}">@endif
  <nav class="seg" aria-label="Filter by status">
    @foreach(['' => 'All', 'live' => 'Live', 'not_connected' => 'Not connected', 'paused' => 'Paused'] + (auth()->user()->isOwner() ? ['suspended' => 'Suspended'] : []) as $k => $l)
      <a class="{{ $status === $k ? 'on' : '' }}" href="{{ route('admin.apps.index', array_filter(['q' => $q, 'status' => $k])) }}" @if($status === $k) aria-current="page" @endif>{{ $l }}</a>
    @endforeach
  </nav>
</form>
@endif

<section class="apps-list" aria-label="Apps">
  @foreach($apps as $a)
    @php($host = $a->domains->first()?->host ?? \App\Services\Domains::mainHost())
    @php($clients = $a->clients->where('revoked', false)->count())
    <a class="card appstrip" href="{{ route('admin.apps.show', $a->key) }}" data-app-card="{{ mb_strtolower($a->name.' '.$a->key.' '.$a->description) }}">
      @include('partials.ui.app-icon', ['app' => $a, 'size' => 'lg'])
      <div class="who">
        <div class="nmrow"><span class="nm">{{ $a->name }}</span>@include('admin.apps.status', ['a' => $a])</div>
        <div class="ds">{{ $a->description ?: $a->key }}</div>
      </div>
      <div class="facts">
        <div><span>People</span><b>{{ $a->grants_count }}</b></div>
        <div><span>Signed in today</span><b>{{ $today[$a->id] ?? 0 }}</b></div>
        <div><span>Organizations</span><b>{{ $a->organizations->count() }}</b></div>
        <div><span>Sign-in page</span><b title="{{ $host }}">{{ $host }}</b></div>
      </div>
      <span class="go" aria-hidden="true">@include('partials.icon', ['i' => 'right', 'iconSize' => 18])</span>
      <div class="foot">Made by {{ $a->publisher?->name ?? '—' }} · {{ $clients }} {{ Str::plural('client', $clients) }} · @if($a->bar_seen_at)Clauth bar seen {{ $a->bar_seen_at->diffForHumans() }}@else<span class="warn-t">Clauth bar not installed yet</span>@endif</div>
    </a>
  @endforeach
  @if($apps->isEmpty() && ($q !== '' || $status !== ''))
    <div class="card empty"><b>No apps match</b><span>Try another name or clear the filter.</span><a class="btn sm" href="{{ route('admin.apps.index') }}">Clear</a></div>
  @endif
  <div class="card appnext" data-app-next>
    <div class="grow"><b>{{ $all->isEmpty() ? 'Connect your first app' : 'Connect your next app' }}</b> <span class="muted">Name it, copy the secret into it, choose who can use it.</span></div>
    <a href="https://helloclauth.com/docs/" target="_blank" rel="noopener">Read the guide</a>
    <button class="btn" type="button" data-open-dialog="#connect">Start</button>
  </div>
</section>
<p class="small muted" data-app-none hidden>No apps match that search.</p>

@include('admin.apps.connect')
@endsection
@push('end')<script src="/js/pages/apps.js?v={{ filemtime(public_path('js/pages/apps.js')) }}" defer></script>@endpush
