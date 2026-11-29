@extends('layouts.admin')
@section('title')
    SFTP transfer access
@endsection
@section('content-header')
    <h1>SFTP staging <small>{{ $instance->name }}</small></h1>
@endsection
@section('content')
<div class="omcp-tool-shell">
    <div class="omcp-tool-hero"><span class="omcp-tool-eyebrow">OMCP / File transfer</span><h2>Per-instance SFTP staging</h2><p>Key-only, isolated transfer account for the assigned owner. No direct live game filesystem access.</p></div>
    <div class="callout callout-warning"><p>Provision and test the separate OpenSSH staging service on the authorized host first. Use a quota-limited filesystem and secure network access. The panel stores only connection metadata; it does not create or revoke SSH keys remotely. Files in /incoming must be reviewed by the operator before import. /outgoing is read-only.</p></div>
    <div class="box"><div class="box-body">
        <p>Expected dedicated account: <code>{{ $username }}</code></p>
        @if (!$access)
            <form method="POST" action="{{ route('admin.nodes.omcp.instances.sftp.action', [$node->id, $instance->id]) }}">
                @csrf
                <input type="hidden" name="action" value="register">
                <label for="host">Authorized accessible SFTP endpoint</label><input id="host" name="host" maxlength="253" required class="form-control">
                <label for="port">Public or securely forwarded TCP port</label><input id="port" name="port" type="number" min="1024" max="65535" required class="form-control">
                <label for="fingerprint">Independently verified host key fingerprint</label><input id="fingerprint" name="fingerprint" maxlength="64" placeholder="SHA256:..." required class="form-control">
                <p><label><input type="checkbox" name="confirmed" value="1" required> I provisioned this dedicated account with only the current owner's public key and verified isolation, quota and connectivity.</label></p>
                <button class="btn btn-primary">Register owner SFTP access</button>
            </form>
        @else
            <p>{{ $access->username }} at {{ $access->host }} (port {{ $access->port }})</p><p>{{ $access->fingerprint }}</p>
            <form method="POST" action="{{ route('admin.nodes.omcp.instances.sftp.action', [$node->id, $instance->id]) }}">
                @csrf
                <input type="hidden" name="action" value="clear">
                <p><label><input type="checkbox" name="confirmed" value="1" required> I have removed the external key, stopped active sessions, and disabled the external endpoint.</label></p>
                <button class="btn btn-danger">Clear revoked access registration</button>
            </form>
        @endif
    </div></div>
</div>
@endsection
