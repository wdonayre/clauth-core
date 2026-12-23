@extends('layouts.console')
@section('title', 'Archived organizations')
@include('admin.orgs._assets')
@section('content')
<div class="crumbs"><a href="{{ route('admin.orgs.index') }}">Organizations</a><span aria-hidden="true">/</span><span>Archive</span></div>
<header class="head">
  <div><h1>Archive</h1><p>Deleted organizations wait here. Restore one to put everything back, or delete it for good.</p></div>
</header>

<div class="card scroll">
  <table class="t">
    <thead><tr><th scope="col">Organization</th><th scope="col">Archived</th><th scope="col">What it had</th><th scope="col">Deleted for good</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
    <tbody>
      @forelse($orgs as $o)
        @php($i = $impact[$o->id])
        <tr>
          <td><b>{{ $o->name }}</b><div class="small muted mono">{{ $o->slug }}@if($o->is_platform) · one of your businesses @endif</div></td>
          <td class="small">{{ $o->deleted_at->format('j M Y') }}<div class="muted">{{ $o->archivedBy?->name ? 'by '.$o->archivedBy->name : '' }}</div></td>
          <td class="small">{{ $i['people'] }} {{ Str::plural('person', $i['people']) }}@if($i['apps'])<div>Publishes {{ implode(', ', $i['apps']) }}</div>@endif @if($i['domains'])<div class="muted">{{ implode(', ', $i['domains']) }}</div>@endif</td>
          <td class="small">@if($o->purgeOn()){{ $o->purgeOn()->format('j M Y') }}<div class="muted">automatically</div>@else<span class="muted">Only when you delete it</span>@endif</td>
          <td><div style="display:flex;gap:8px;justify-content:flex-end;flex-wrap:wrap">
            <form method="post" action="{{ route('admin.orgs.unarchive', $o->id) }}">@csrf<button class="btn sm">Restore</button></form>
            <button class="btn sm danger" type="button" data-open-dialog="#purge-{{ $o->id }}">Delete for good</button>
          </div></td>
        </tr>
      @empty
        <tr><td colspan="5"><div class="empty"><b>The archive is empty</b><span>Deleting an organization (its Settings tab) moves it here first.</span></div></td></tr>
      @endforelse
    </tbody>
  </table>
</div>

@foreach($orgs as $o)
  @php($i = $impact[$o->id])
  <dialog class="dlg" id="purge-{{ $o->id }}" aria-labelledby="purge-h-{{ $o->id }}" @if(session('open') === $o->id) data-open-on-load @endif>
    <form method="post" action="{{ route('admin.orgs.purge', $o->id) }}">@csrf @method('delete')
      <div class="dlg-h"><h2 id="purge-h-{{ $o->id }}">Delete {{ $o->name }} for good?</h2><p>This can’t be undone. Download its data first from a restored copy if you need it.</p></div>
      <div class="dlg-b" style="display:flex;flex-direction:column;gap:12px">
        @if($i['blocker'])
          <p class="err" style="margin:0">{{ $i['blocker'] }}</p>
        @else
          <ul class="small" style="margin:0;padding-left:18px;display:flex;flex-direction:column;gap:4px">
            <li>Its memberships, access, job roles, invites and sign-in addresses are removed.</li>
            @if($i['apps'])<li><b>{{ implode(', ', $i['apps']) }}</b> {{ count($i['apps']) === 1 ? 'is' : 'are' }} deleted, with {{ count($i['apps']) === 1 ? 'its' : 'their' }} clients and roles.</li>@endif
            <li>{{ $i['accounts'] }} {{ $i['accounts'] === 1 ? 'account is' : 'accounts are' }} deleted: {{ $i['accounts'] === 1 ? 'that person is' : 'those people are' }} in no other organization.@if($i['people'] > $i['accounts']) The others keep their accounts. @endif</li>
          </ul>
          <label class="f"><span>Type <b class="mono">{{ $o->slug }}</b> to confirm</span><input class="in mono" name="confirm" required autocomplete="off">@if(session('open') === $o->id)@error('confirm')<span class="err">{{ $message }}</span>@enderror @endif</label>
        @endif
      </div>
      <div class="dlg-f"><button class="btn" type="button" data-close-dialog>Cancel</button>@unless($i['blocker'])<button class="btn danger solid">Delete for good</button>@endunless</div>
    </form>
  </dialog>
@endforeach
@endsection
