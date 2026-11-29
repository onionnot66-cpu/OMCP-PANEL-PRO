@extends('layouts.admin')
@section('title')
    {{ $instance->name }}: Worlds & backups
@endsection
@section('content-header')
    <h1>World Manager <small>{{ $instance->name }}</small></h1>
    <ol class="breadcrumb"><li><a href="{{ route('admin.nodes.omcp.instances', $node->id) }}">Instances</a></li><li class="active">Worlds</li></ol>
@endsection
@section('content')
<div class="omcp-tool-shell">
    <div class="omcp-tool-hero"><span class="omcp-tool-eyebrow">OMCP / Game tools</span><h2>Protect your worlds</h2><p>{{ $instance->name }} · Local snapshots, verified restore copies and private archive transfer</p></div>
<div class="callout callout-warning">
    <h4>Offline world operations</h4>
    <p>Stop the server. Enable --allow-fleet-worlds on its connector. A backup covers one world directory, not all server files. Five backups per instance, each up to 256 MiB of world contents. Restore creates a new folder and never replaces the original world. Only Vanilla supports automatic activation. Paper/Purpur dimension folders need independent backups and manual configuration.</p>
</div>
<div class="row">
    <div class="col-md-6">
        <div class="box box-primary">
            <div class="box-header with-border"><h3 class="box-title">World directories</h3></div>
            <div class="box-body">
                <button type="button" id="worldRefresh" class="btn btn-default worldAction">Refresh worlds</button>
                <div id="worldList" style="margin-top:12px"></div>
            </div>
        </div>
    </div>
    <div class="col-md-6">
        <div class="box box-default">
            <div class="box-header with-border"><h3 class="box-title">Local world backups</h3></div>
            <div class="box-body">
                <button type="button" id="backupRefresh" class="btn btn-default worldAction">Refresh backups</button>
                <label for="restoreName">New restore folder</label>
                <input id="restoreName" class="form-control" maxlength="48" placeholder="restored-world">
                <div id="backupList" style="margin-top:12px"></div>
            </div>
        </div>
    </div>
</div>
<div class="box box-primary">
    <div class="box-header with-border"><h3 class="box-title">Full server snapshots</h3></div>
    <div class="box-body">
        <p>Stop the server first. Native fleets require explicit trusted-native-tools opt-in and trusted workloads. Snapshots include all regular game files and directories (up to 4 GiB, 100,000 entries). Restore requires the same software, version, runtime and port. The previous server directory is retained; a local operator must archive it before another restore. No automatic deletion.</p>
        <button type="button" id="fullBackupRefresh" class="btn btn-default worldAction">Refresh snapshots</button>
        <button type="button" id="fullBackupCreate" class="btn btn-primary worldAction">Create server snapshot</button>
        <div id="fullBackupList" style="margin-top:12px"></div>
    </div>
</div>
<div class="box box-primary">
    <div class="box-header with-border"><h3 class="box-title">World ZIP transfer</h3></div>
    <div class="box-body">
        <p>Upload a ZIP with level.dat at its root. Up to 256 MiB per transfer. Select the same ZIP and world name to resume an interrupted upload. Import creates a new world. Backup exports are available for one hour.</p>
        <label for="importName">New world folder</label><input id="importName" class="form-control" maxlength="48" placeholder="imported-world">
        <label for="importArchive">World ZIP</label><input id="importArchive" type="file" accept=".zip,application/zip">
        <button type="button" id="worldImport" class="btn btn-primary worldAction">Upload or resume</button>
        <button type="button" id="cancelWorldUpload" class="btn btn-default" disabled>Cancel upload</button>
        <progress id="worldProgress" max="100" value="0" style="width:100%;margin-top:8px"></progress>
        <div id="worldDownload"></div>
    </div>
</div>
<pre id="worldStatus" role="status" style="white-space:pre-wrap;overflow-wrap:anywhere">No job submitted.</pre>
</div>
@endsection
@section('footer-scripts')
@parent
<script>
(function () {
    const url = '{{ route('admin.nodes.omcp.instances.worlds.action', [$node->id, $instance->id]) }}';
    const transferUrl = '{{ route('admin.nodes.omcp.instances.worlds.transfer', [$node->id, $instance->id]) }}';
    const downloadUrl = '{{ route('admin.nodes.omcp.instances.worlds.download', [$node->id, $instance->id, 'JOB_ID']) }}';
    const resultUrl = '{{ route('admin.nodes.omcp.diagnostic.result', [$node->id, 'JOB_ID']) }}';
    const status = $('#worldStatus');
    let busy = false;
    function renderWorlds(names) {
        const list = $('#worldList').empty();
        names.forEach(name => {
            const row = $('<div>').addClass('well well-sm');
            $('<strong>').text(name).appendTo(row);
            $('<button type="button">').addClass('btn btn-default btn-xs worldAction').text('Backup').on('click', () => {
                if (window.confirm('Create a local backup of this stopped world?')) submit({action:'world_backup',world:name,confirmed:1});
            }).appendTo(row);
            @if ($instance->software === 'vanilla')
            $('<button type="button">').addClass('btn btn-primary btn-xs worldAction').text('Activate on restart').on('click', () => {
                if (window.confirm('Change active Vanilla world? Existing worlds are retained.')) submit({action:'world_activate',world:name,confirmed:1});
            }).appendTo(row);
            @endif
            row.appendTo(list);
        });
        if (!names.length) list.text('No recognized world folders.');
    }
    function renderBackups(items) {
        const list = $('#backupList').empty();
        items.forEach(item => {
            const row = $('<div>').addClass('well well-sm');
            $('<strong>').text(item.world + ' · ' + item.bytes + ' bytes').appendTo(row);
            $('<p>').css('overflow-wrap','anywhere').text(item.id + ' | SHA-256: ' + item.sha256).appendTo(row);
            $('<button type="button">').addClass('btn btn-primary btn-xs worldAction').text('Restore copy').on('click', () => {
                const target = $('#restoreName').val();
                if (!/^[A-Za-z0-9][A-Za-z0-9_-]{0,47}$/.test(target)) {status.text('Enter a safe new world folder name.');return;}
                if (window.confirm('Restore into new folder ' + target + '?')) submit({action:'world_restore',world:target,backup_id:item.id,backup_sha256:item.sha256,confirmed:1});
            }).appendTo(row);
            $('<button type="button">').addClass('btn btn-default btn-xs worldAction').text('Export ZIP').attr('data-oversize',item.bytes>268435456 ? '1' : '0').prop('disabled',item.bytes>268435456).on('click', () => {
                submitTransfer({direction:'export',backup_id:item.id,backup_sha256:item.sha256,confirmed:1});
            }).appendTo(row);
            row.appendTo(list);
        });
        if (!items.length) list.text('No local backups.');
    }
    function renderFullBackups(items) {
        const list = $('#fullBackupList').empty();
        items.forEach(item => {
            const row = $('<div>').addClass('well well-sm');
            $('<strong>').text(item.software + ' ' + item.version + ' · ' + item.bytes + ' bytes').appendTo(row);
            $('<p>').css('overflow-wrap','anywhere').text(item.id + ' | SHA-256: ' + item.sha256).appendTo(row);
            $('<button type="button">').addClass('btn btn-warning btn-xs worldAction').text('Restore server').on('click', () => {
                if (window.confirm('Replace the stopped server with this snapshot? The old directory will be retained outside the game.')) submit({action:'world_full_restore',backup_id:item.id,backup_sha256:item.sha256,confirmed:1});
            }).appendTo(row);
            row.appendTo(list);
        });
        if (!items.length) list.text('No full server snapshots.');
    }
    function submit(body) {
        if (busy) return;
        busy = true; $('.worldAction').prop('disabled',true);
        status.text('Submitting...');
        const finish = () => {busy=false;$('.worldAction').not('[data-oversize="1"]').prop('disabled',false);};
        $.ajax({url:url,method:'POST',data:body,dataType:'json',headers:{'X-CSRF-TOKEN':'{{ csrf_token() }}'}})
            .done(data => {
                let attempts=0;
                function poll() {
                    $.getJSON(resultUrl.replace('JOB_ID',encodeURIComponent(data.id))).done(job => {
                        status.text(job.state + ': ' + (job.result || ''));
                        if (['queued','running'].includes(job.state) && ++attempts<420) {setTimeout(poll,3000);return;}
                        try {
                            if (job.state==='succeeded' && body.action==='world_list') renderWorlds(JSON.parse(job.result));
                            if (job.state==='succeeded' && body.action==='world_backup_list') renderBackups(JSON.parse(job.result));
                            if (job.state==='succeeded' && body.action==='world_full_backup_list') renderFullBackups(JSON.parse(job.result));
                        } catch (_) {status.text('Invalid world result.');}
                        finish();
                    }).fail(() => {status.text('Job unavailable.');finish();});
                }
                poll();
            }).fail(xhr => {status.text(xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : 'World job rejected.');finish();});
    }
    function submitTransfer(body) {
        if (busy) return;
        busy=true; $('.worldAction').prop('disabled',true);
        $('#worldProgress').val(0); $('#worldDownload').empty(); status.text('Submitting transfer...');
        const finish=()=>{busy=false;$('.worldAction').not('[data-oversize="1"]').prop('disabled',false);};
        const form=new FormData();
        Object.keys(body).forEach(key=>form.append(key,body[key]));
        $.ajax({url:transferUrl,method:'POST',data:form,processData:false,contentType:false,dataType:'json',
            headers:{'X-CSRF-TOKEN':'{{ csrf_token() }}'},xhr:function(){
                const xhr=$.ajaxSettings.xhr();
                if(xhr.upload) xhr.upload.addEventListener('progress',e=>{
                    if(e.lengthComputable) $('#worldProgress').val(Math.round(100*e.loaded/e.total));
                });
                return xhr;
            }}).done(data=>{
                $('#worldProgress').val(100);
                let attempts=0;
                function poll(){
                    $.getJSON(resultUrl.replace('JOB_ID',encodeURIComponent(data.id))).done(job=>{
                        status.text(job.state + ': ' + (job.result || ''));
                        if(['queued','running'].includes(job.state)&&++attempts<420){setTimeout(poll,3000);return;}
                        if(job.state==='succeeded'&&body.direction==='export'){
                            $('<a>').addClass('btn btn-success').attr('href',downloadUrl.replace('JOB_ID',encodeURIComponent(data.id))).text('Download verified ZIP (expires in one hour)').appendTo('#worldDownload');
                        }
                        finish();
                    }).fail(()=>{status.text('Transfer job unavailable.');finish();});
                }
                poll();
            }).fail(xhr=>{status.text(xhr.responseJSON&&xhr.responseJSON.message?xhr.responseJSON.message:'Transfer rejected; check server upload limits.');finish();});
    }
    const uploads='{{ route('admin.nodes.omcp.instances.worlds.uploads.begin', [$node->id, $instance->id]) }}';
    const csrf='{{ csrf_token() }}';
    let session=null, aborter=null;
    async function requestUpload(url,method,body,headers={},signal) {
        const response=await fetch(url,{method,body,signal,credentials:'same-origin',headers:{'X-CSRF-TOKEN':csrf,'Accept':'application/json',...headers}});
        if(!response.ok)throw new Error((await response.json().catch(()=>({}))).message||('Upload HTTP '+response.status));
        return response.status===204?{}:response.json();
    }
    $('#cancelWorldUpload').on('click',()=>{
        if(aborter && window.confirm('Cancel and discard this unfinished upload?')) aborter.abort();
    });
    $('#worldImport').on('click',async ()=>{
        if(busy)return;
        const world=$('#importName').val(),file=$('#importArchive')[0].files[0];
        if(!/^[A-Za-z0-9][A-Za-z0-9_-]{0,47}$/.test(world)||!file||!file.size||file.size>268435456){status.text('Choose a new world name and ZIP up to 256 MiB.');return;}
        if(!window.crypto?.subtle){status.text('Secure HTTPS or loopback access is required to check file integrity.');return;}
        if(!window.confirm('Import this ZIP into a new world directory?'))return;
        const chunk=1048576, hashes=[];
        busy=true;session=null;aborter=new AbortController();
        $('.worldAction').prop('disabled',true);$('#cancelWorldUpload').prop('disabled',false);
        const signal=aborter.signal;
        try{
            for(let offset=0;offset<file.size;offset+=chunk){
                if(signal.aborted)throw new Error('Cancelled');
                status.text('Checking file integrity · '+Math.floor(offset/file.size*100)+'%');
                const raw=await file.slice(offset,offset+chunk).arrayBuffer();
                const digest=new Uint8Array(await crypto.subtle.digest('SHA-256',raw));
                hashes.push(Array.from(digest,x=>x.toString(16).padStart(2,'0')).join(''));
            }
            const info=await requestUpload(uploads,'POST',JSON.stringify({world,bytes:file.size,hashes,confirmed:true}),{'Content-Type':'application/json'},signal);
            session=uploads+'/'+encodeURIComponent(info.id);
            let offset=info.offset;
            while(!info.job && offset<file.size){
                const data=await requestUpload(session,'PUT',file.slice(offset,offset+chunk),{'Content-Type':'application/octet-stream','X-OMCP-Offset':String(offset)},signal);
                if(!Number.isInteger(data.offset)||data.offset<=offset||data.offset>file.size)throw new Error('Unexpected server offset');
                offset=data.offset;$('#worldProgress').val(Math.round(100*offset/file.size));status.text('Uploaded '+offset+' / '+file.size+' bytes');
            }
            const job=info.job||(await requestUpload(session+'/finish','POST',undefined,{},signal)).id;
            $('#worldProgress').val(100);status.text('Import queued · '+job);
        }catch(error){
            if(signal.aborted && session){
                try{await requestUpload(session,'DELETE');status.text('Upload cancelled.');}catch(e){status.text(e.message);}
            }else status.text(signal.aborted?'Upload cancelled.':error.message+' · Select the same file to resume.');
        }finally{
            aborter=null;busy=false;$('#cancelWorldUpload').prop('disabled',true);$('.worldAction').not('[data-oversize="1"]').prop('disabled',false);
        }
    });
    $('#worldRefresh').on('click',()=>submit({action:'world_list'}));
    $('#backupRefresh').on('click',()=>submit({action:'world_backup_list'}));
    $('#fullBackupRefresh').on('click',()=>submit({action:'world_full_backup_list'}));
    $('#fullBackupCreate').on('click',()=>{if(window.confirm('Create a full offline server snapshot?'))submit({action:'world_full_backup',confirmed:1});});
})();
</script>
@endsection
