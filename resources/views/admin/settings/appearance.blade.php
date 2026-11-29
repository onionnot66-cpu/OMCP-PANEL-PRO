@extends('layouts.admin')
@section('title', 'Appearance')
@section('content-header')
<h1>Panel appearance</h1>
@endsection
@section('content')
<div class="box"><div class="box-body">
<form id="omcp-editor" class="omcp-appearance-form" data-endpoint="{{ route('admin.settings.appearance.update') }}" data-revision="{{ $revision }}">
    @csrf
    <div class="omcp-actions"><a href="{{ route('admin.settings') }}">Settings</a>
        <label>Preview preset<select id="omcp-preset"><option value="">Current theme</option><option value="dark">Midnight</option><option value="light">Daylight</option><option value="forest">Forest</option></select></label>
    </div>
    <fieldset><legend>Palette and surfaces</legend><div class="omcp-fields">
    @foreach(\Pterodactyl\Services\Omcp\Appearance::COLORS as $key)
        <label>{{ ucfirst($key) }}<input type="color" data-field="{{ $key }}" value="{{ $theme[$key] }}"></label>
    @endforeach
    <label>Color mode<select data-field="mode"><option>dark</option><option>light</option></select></label>
    <label>Font<select data-field="font"><option value="system">System UI</option><option value="plex">IBM Plex Sans (if installed)</option><option value="serif">Serif</option><option value="mono">Monospace</option></select></label>
    @foreach(['radius'=>['Corner radius (px)',0,32],'blur'=>['Glass blur (px)',0,32],'opacity'=>['Surface opacity (%)',55,100],'animation'=>['Transition time (ms)',0,600]] as $key => [$label,$min,$max])
        <label>{{ $label }}<input type="number" required min="{{ $min }}" max="{{ $max }}" data-field="{{ $key }}"></label>
    @endforeach
    </div></fieldset>
    <fieldset><legend>Brand assets</legend><p>Enter a file path under <code>/branding/</code>. Leave a field empty to use the default.</p>
    <div class="omcp-fields">
    @foreach(['logo'=>'Panel logo','loginLogo'=>'Login logo','favicon'=>'Favicon','backgroundImage'=>'Background image','loginVideo'=>'Login video','footer'=>'Login footer'] as $key=>$label)
        <label>{{ $label }}<input type="text" maxlength="{{ $key === 'footer' ? 100 : 192 }}" data-field="{{ $key }}"></label>
    @endforeach
    </div></fieldset>
    <div class="omcp-actions">
        <button class="btn btn-primary" type="submit">Save theme</button>
        <button class="btn btn-default" type="button" data-operation="reset">Restore defaults</button>
        <button class="btn btn-default" type="button" data-operation="rollback" @disabled(!$canRollback)>Roll back</button>
        <button class="btn btn-default" type="button" id="omcp-export">Export JSON</button>
        <label>Import JSON<input type="file" id="omcp-import" accept="application/json,.json"></label>
    </div>
    <p id="omcp-theme-status" role="status"></p>
</form></div></div>
<script src="{{ asset('js/omcp-theme-editor.js') }}" defer></script>
@endsection
