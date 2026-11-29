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
    <div class="callout callout-warning"><p>Provision and test the separate OpenSSH staging service on the authorized host first. Use a quota-limited filesystem and secure network access. The panel stores only connection metadata; it does not create or revoke SSH keys remotely. Files in /incoming must be reviewed by the operator before import. The optional ACL bridge can import/export world ZIPs while the server is stopped. /outgoing is read-only.</p></div>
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
                <p><label><input type="checkbox" name="confirmed" value="1" required> I have removed the external key, stopped active sessions, disabled forwarding, and securely archived or removed the previous owner's staged data.</label></p>
                <button class="btn btn-danger">Clear revoked access registration</button>
            </form>
        @endif
    </div></div>
    @if ($access && (int) $access->owner_id === (int) $instance->owner_id)
    <div class="box"><div class="box-body">
        <h3>Offline SFTP world exchange</h3><p>Requires the connector's --allow-fleet-sftp-bridge flag and node-local SFTP account with connector ACLs. Stop the server first. Maximum archive size is 264 MiB; expanded world limit is 256 MiB. Review the archive and its SHA-256 independently.</p>
        <form class="sftpTransfer">
            <input type="hidden" name="action" value="world_sftp_import">
            <label>Filename in /incoming</label><input name="file" required class="form-control" maxlength="52" placeholder="world.zip">
            <label>New world directory</label><input name="world" required class="form-control" maxlength="48">
            <label>Verified archive SHA-256</label><input name="transfer_sha256" required class="form-control" maxlength="64">
            <label><input type="checkbox" name="confirmed" value="1" required> I reviewed the trusted archive and authorize importing it into a new folder.</label>
            <button class="btn btn-primary">Import world ZIP</button>
        </form>
        <hr>
        <form class="sftpTransfer">
            <input type="hidden" name="action" value="world_sftp_export">
            <label>Local world backup UUID (from World Manager)</label><input name="backup_id" required class="form-control" maxlength="36">
            <label>Backup SHA-256</label><input name="backup_sha256" required class="form-control" maxlength="64">
            <label><input type="checkbox" name="confirmed" value="1" required> I authorize exporting this backup to the current owner's SFTP staging.</label>
            <button class="btn btn-primary">Export verified backup</button>
        </form>
        <pre id="sftpJob" role="status">No transfer submitted.</pre>
    </div></div>
    @endif
</div>
@endsection
@section('footer-scripts')
@parent
<script>
(function(){
    let busy=false;
    const url='{{ route('admin.nodes.omcp.instances.sftp.transfer', [$node->id, $instance->id]) }}';
    const result='{{ route('admin.nodes.omcp.diagnostic.result', [$node->id, 'JOB_ID']) }}';
    const status=$('#sftpJob');
    $('.sftpTransfer').on('submit',function(event){
        event.preventDefault();if(busy)return;
        busy=true;$('.sftpTransfer button').prop('disabled',true);
        const finish=()=>{busy=false;$('.sftpTransfer button').prop('disabled',false);};
        $.ajax({url:url,method:'POST',data:$(this).serialize(),dataType:'json',headers:{'X-CSRF-TOKEN':'{{ csrf_token() }}'}})
        .done(data=>{
            let attempts=0;
            function poll(){
                $.getJSON(result.replace('JOB_ID',encodeURIComponent(data.id))).done(job=>{
                    status.text(job.state+': '+(job.result||''));
                    if(['queued','running'].includes(job.state)&&++attempts<420){setTimeout(poll,3000);return;}
                    finish();
                }).fail(()=>{status.text('Job unavailable');finish();});
            }poll();
        }).fail(xhr=>{status.text(xhr.responseJSON&&xhr.responseJSON.message?xhr.responseJSON.message:'Transfer rejected');finish();});
    });
})();
</script>
@endsection
