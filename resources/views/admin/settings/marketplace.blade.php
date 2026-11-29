@extends('layouts.admin')
@section('title', 'Marketplace')
@section('content-header')
<h1>Marketplace</h1>
@endsection
@section('content')
@if(session('market_notice'))<p class="alert alert-success" role="status">{{ session('market_notice') }}</p>@endif
<div class="box"><div class="box-body">
<form class="omcp-actions" action="{{ route('admin.settings.marketplace.import') }}" method="post" enctype="multipart/form-data">
    @csrf
    <label>Signed package ZIP <input type="file" name="package" accept=".zip" required></label>
    <button class="btn btn-primary" type="submit">Import package</button>
</form>
</div></div>
<form class="omcp-actions" method="get" action="{{ route('admin.settings.marketplace') }}">
    <label for="market-query">Search packages</label><input id="market-query" class="form-control" style="max-width:24em" type="search" name="q" maxlength="80" value="{{ $query['q'] ?? '' }}">
    <label for="market-kind">Type</label><select name="kind" id="market-kind"><option value="">All</option>@foreach(['extension'=>'Extensions','theme'=>'Themes'] as $kind=>$label)<option value="{{ $kind }}" @selected(($query['kind'] ?? '')===$kind)>{{ $label }}</option>@endforeach</select>
    <button class="btn btn-default">Search</button>
</form>
@forelse($packages as $p)
@php($latest = reset($p['versions']))
<section class="box" style="margin-top:1rem"><div class="box-header"><h2 class="box-title">{{ $latest['name'] }}</h2></div><div class="box-body">
    <p>{{ $latest['description'] }}</p>
    <p><code>{{ $p['id'] }}</code> &middot; {{ ucfirst($p['kind']) }} &middot; {{ $p['active'] ? 'Active '.$p['active'] : 'Disabled' }}</p>
    <details><summary>Versions and approvals</summary>
    @foreach($p['versions'] as $ver=>$m)
    <form method="post" action="{{ route('admin.settings.marketplace.change',$p['id']) }}" class="well">
        @csrf
        <input type="hidden" name="expected" value="{{ $p['active'] }}">
        <input type="hidden" name="version" value="{{ $ver }}">
        <strong>{{ $ver }}</strong> &middot; Publisher {{ explode('.',$p['id'])[0] }} &middot; {{ $m['trusted'] ? 'Trusted signing key' : 'Signing key unavailable' }}
        <p>{{ $m['description'] }}</p>
        @if($m['requires'])<p>Requires @foreach($m['requires'] as $dependency=>$version)<code>{{ $dependency }} {{ $version }}</code> @endforeach</p>@endif
        @if($m['trusted'] && $p['active'] !== $ver)
        <label><input type="checkbox" required name="approved[]" value="{{ $m['permissions'][0] }}"> Allow <code>{{ $m['permissions'][0] }}</code></label>
        <button class="btn btn-sm btn-primary" name="operation" value="enable">Enable {{ $ver }}</button>
        @if($p['previous'] === $ver)<button class="btn btn-sm btn-default" name="operation" value="rollback">Roll back to {{ $ver }}</button>@endif
        @endif
    </form>
    @endforeach
    </details>
    <form method="post" action="{{ route('admin.settings.marketplace.change',$p['id']) }}" class="omcp-actions">
        @csrf
        <input type="hidden" name="expected" value="{{ $p['active'] }}">
        @if($p['active'])
            <button class="btn btn-default" name="operation" value="disable">Disable</button>
            @if($p['kind']==='theme')
            <input type="hidden" name="theme_revision" value="{{ $revision }}">
            <button class="btn btn-primary" name="operation" value="apply">Apply theme to panel</button>
            @endif
        @else
            <button class="btn btn-danger" name="operation" value="remove" onclick="return confirm('Remove this package and all imported versions?')">Remove package</button>
        @endif
    </form>
</div></section>
@empty
<p style="margin:1.5rem 0">No matching packages. Import a ZIP from a configured publisher to add a package.</p>
@endforelse
@endsection
