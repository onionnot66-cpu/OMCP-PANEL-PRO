@extends('layouts.admin')

@section('title')
    {{ $node->name }}: OMCP instances
@endsection

@section('content-header')
    <h1>OMCP Instances <small>{{ $node->name }}</small></h1>
    <ol class="breadcrumb">
        <li><a href="{{ route('admin.index') }}">Admin</a></li>
        <li><a href="{{ route('admin.nodes') }}">Nodes</a></li>
        <li><a href="{{ route('admin.nodes.view.configuration', $node->id) }}">Configuration</a></li>
        <li class="active">OMCP instances</li>
    </ol>
@endsection

@section('content')
<div class="callout callout-warning">
    <h4>Experimental trusted instance management</h4>
    <p>An updated connector with manifest sync and provisioning can authorize new reservations when an install job arrives. Static manifests still require local authorization and restart. Use a dedicated OMCP node; do not mix this registry with Wings or the single-server test runtime. Resource budgets are accounting values, not operating-system limits. Container retirement requires a stopped instance and an updated connector. It keeps all files, blocks further execution, and permits RAM/port release only after verified confirmation. Native retirement requires local reconciliation.</p>
</div>
<div class="checkbox"><label><input type="checkbox" id="fleetEula"> I have read and accept the <a href="https://www.minecraft.net/eula" target="_blank" rel="noopener noreferrer">Minecraft EULA</a> for installations.</label></div>
@if (session('omcp_install_job'))
<div class="alert alert-info" id="omcpCreateProgress" data-url="{{ route('admin.nodes.omcp.diagnostic.result', [$node->id, session('omcp_install_job')]) }}" role="status">Minecraft installation queued. The server is not started automatically.</div>
@endif
<pre id="fleetOutput" role="status" style="white-space:pre-wrap;max-height:350px;overflow:auto">No runtime job selected.</pre>
<div class="row">
    <div class="col-md-6">
        <div class="box box-primary">
            <div class="box-header with-border"><h3 class="box-title">Reserve a server</h3></div>
            <form method="POST" action="{{ route('admin.nodes.omcp.instances.store', $node->id) }}">
                @csrf
                <div class="box-body">
                    <div class="form-group"><label for="name">Server name</label><input id="name" name="name" class="form-control" required maxlength="100" value="{{ old('name') }}"></div>
                    <div class="form-group"><label for="owner_id">Server owner</label>
                        <select id="owner_id" name="owner_id" class="form-control" required>
                            @if ($selectedOwner)<option value="{{ $selectedOwner->id }}" selected>{{ $selectedOwner->username }} · {{ $selectedOwner->email }}</option>@endif
                        </select>
                        <p class="text-muted small">Search existing panel accounts by email.</p>
                    </div>
                    <div class="form-group">
                        <label for="runtime">Required connector runtime</label>
                        <select id="runtime" name="runtime" class="form-control" required>
                            <option value="">Choose a runtime</option>
                            @foreach (['native' => 'Trusted native Java', 'podman' => 'Rootless Podman', 'docker' => 'Rootless Docker'] as $id => $label)
                                <option value="{{ $id }}" @selected(old('runtime', $connectorRuntime) === $id)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="form-group"><label for="software">Software</label><select id="software" name="software" class="form-control">@foreach (['paper', 'purpur', 'vanilla'] as $software)<option value="{{ $software }}" @selected(old('software', 'paper') === $software)>{{ ucfirst($software) }}</option>@endforeach</select></div>
                    <div class="form-group"><label for="version">Exact version</label><input id="version" name="version" class="form-control" placeholder="1.21.4" maxlength="32" required value="{{ old('version') }}"></div>
                    <div class="form-group"><label for="port">Reserved TCP port (0 = automatic)</label><input id="port" name="port" type="number" min="0" max="65535" class="form-control" required value="{{ old('port', 0) }}"></div>
                    <div class="form-group"><label for="memory_mib">RAM budget (MiB)</label><input id="memory_mib" name="memory_mib" type="number" min="128" max="1048576" class="form-control" required value="{{ old('memory_mib', 1024) }}"></div>
                    <div class="form-group"><label for="disk_mib">Disk budget (MiB)</label><input id="disk_mib" name="disk_mib" type="number" min="512" max="1073741824" class="form-control" required value="{{ old('disk_mib', 4096) }}"></div>
                </div>
                <div class="box-footer">
                    <div class="checkbox"><label><input name="install_now" value="1" type="checkbox" @checked(old('install_now', $liveCreate)) @disabled(!$liveCreate)> Install Minecraft immediately after reservation (requires live manifest connector)</label></div>
                    <div class="checkbox"><label><input name="accept_eula" value="1" type="checkbox" @checked(old('accept_eula'))> I accept the <a href="https://www.minecraft.net/eula" target="_blank" rel="noopener noreferrer">Minecraft EULA</a> for this server.</label></div>
                    <button type="submit" class="btn btn-primary">Create server</button>
                </div>
            </form>
        </div>
    </div>
    <div class="col-md-6">
        <div class="box box-default">
            <div class="box-header with-border"><h3 class="box-title">Node budgets</h3></div>
            <div class="box-body">
                <p>RAM reserved: {{ $instances->whereNull('retired_at')->sum('memory_mib') }} / {{ $node->memory }} MiB</p>
                <p>Disk reserved (including retained worlds): {{ $instances->sum('disk_mib') }} / {{ $node->disk }} MiB</p>
                <p>Active reservations: {{ $instances->whereNull('retired_at')->count() }} / 32</p>
            </div>
        </div>
    </div>
    <div class="col-xs-12">
        <div class="box box-primary">
            <div class="box-header with-border"><h3 class="box-title">Reserved instances</h3></div>
            <div class="box-body table-responsive">
                <table class="table table-hover">
                    <thead><tr><th>Name / ID</th><th>Owner ID</th><th>Software</th><th>Port</th><th>RAM</th><th>Disk</th><th>State</th><th>Action</th></tr></thead>
                    <tbody>
                        @forelse ($instances as $instance)
                            <tr>
                                <td>{{ $instance->name }}<br><small>{{ $instance->id }}</small></td>
                                <td>{{ $instance->owner_id ?? 'Unassigned' }}</td>
                                <td>{{ ucfirst($instance->software) }} {{ $instance->version }}<br><small>{{ $instance->runtime ?? 'Legacy runtime selection' }}</small></td>
                                <td>{{ $instance->retired_at ? 'Released (was ' . $instance->retired_port . ')' : $instance->port }}</td><td>{{ $instance->retired_at ? 'Released' : $instance->memory_mib . ' MiB' }}</td><td>{{ $instance->disk_mib }} MiB</td>
                                @php
                                    $retirement = $retirementJobs->get($instance->retirement_job_id);
                                    $retirementState = $retirement->state ?? 'unavailable';
                                    if ($retirement && in_array($retirementState, ['queued','running'], true) && \Illuminate\Support\Carbon::parse($retirement->expires_at)->lte(now())) {
                                        $retirementState = 'expired';
                                    }
                                    $canFinalize = $retirementState === 'succeeded' && $retirement->result === 'retired:' . $instance->id;
                                @endphp
                                <td>{{ $instance->retired_at ? 'Retired; files retained' : ($instance->retirement_job_id ? 'Retirement requested' : ($instance->runtime_requested_at ? 'Runtime requested; verify status' : 'Reserved')) }}
                                    @if ($instance->retirement_job_id && !$instance->retired_at)<br><small>{{ ucfirst($retirementState) }}@if ($retirement && !$canFinalize && $retirement->result): {{ $retirement->result }}@endif</small>@endif
                                </td>
                                <td>
                                    @if (!$instance->retired_at)
                                    <div class="btn-group" style="margin-bottom:6px">
                                        @foreach ($instance->retirement_job_id ? ['stop','kill','status','console','metrics'] : ['install','start','stop','restart','kill','status','console','metrics'] as $action)
                                            <button type="button" class="btn btn-default btn-xs omcpInstanceAction" data-action="{{ $action }}" data-url="{{ route('admin.nodes.omcp.instances.action', [$node->id, $instance->id]) }}">{{ ucfirst($action) }}</button>
                                        @endforeach
                                    </div>
                                    @if (!$instance->retirement_job_id)
                                    <div class="input-group" style="margin-bottom:6px">
                                        <input type="text" class="form-control input-sm omcpFleetCommand" maxlength="256" autocomplete="off" aria-label="Restricted console command for {{ $instance->name }}" placeholder="list, save-all, say Hello">
                                        <span class="input-group-btn"><button type="button" class="btn btn-primary btn-sm omcpInstanceAction" data-action="command" data-url="{{ route('admin.nodes.omcp.instances.action', [$node->id, $instance->id]) }}">Send</button></span>
                                    </div>
                                    @endif
                                    @if (!$instance->retirement_job_id)
                                    <a class="btn btn-default btn-xs" href="{{ route('admin.nodes.omcp.instances.sftp', [$node->id, $instance->id]) }}">SFTP staging</a>
                                    <a class="btn btn-default btn-xs" href="{{ route('admin.nodes.omcp.instances.network', [$node->id, $instance->id]) }}">Networking</a>
                                    @endif
                                    @if (in_array($instance->runtime, ['docker', 'podman'], true) && !$instance->retirement_job_id)
                                    <a class="btn btn-default btn-xs" href="{{ route('admin.nodes.omcp.instances.modpacks', [$node->id, $instance->id]) }}">Modpack staging</a>
                                    <a class="btn btn-default btn-xs" href="{{ route('admin.nodes.omcp.instances.versions', [$node->id, $instance->id]) }}">Version changer</a>
                                    @endif
                                    @if (!$instance->retirement_job_id && (in_array($instance->runtime, ['docker', 'podman'], true) || ($instance->runtime === 'native' && $nativeTools)))
                                    <a class="btn btn-default btn-xs" href="{{ route('admin.nodes.omcp.instances.worlds', [$node->id, $instance->id]) }}">Worlds &amp; backups</a>
                                    @endif
                                    @if (in_array($instance->runtime, ['docker', 'podman'], true) && in_array($instance->software, ['paper', 'purpur'], true) && !$instance->retirement_job_id)
                                    <a class="btn btn-default btn-xs" href="{{ route('admin.nodes.omcp.instances.plugins', [$node->id, $instance->id]) }}">Plugin manager</a>
                                    @endif
                                    @if (in_array($instance->runtime, ['docker', 'podman'], true) && $instance->owner_id && !$instance->retirement_job_id)
                                    <form method="POST" action="{{ route('admin.nodes.omcp.instances.controls', [$node->id, $instance->id]) }}" onsubmit="return confirm('Change trusted owner controls? Only grant access to trusted owners and trusted workloads; console may contain sensitive game data. Revocation cancels queued jobs, not in-flight work.');">
                                        @csrf
                                        <input type="hidden" name="enabled" value="{{ $instance->control_grant_id ? 0 : 1 }}">
                                        <input type="hidden" name="trusted_confirmed" value="1">
                                        <button type="submit" class="btn btn-default btn-xs">{{ $instance->control_grant_id ? 'Revoke owner controls' : 'Grant trusted owner controls' }}</button>
                                    </form>
                                    @endif
                                    @if (in_array($instance->runtime, [null, 'docker', 'podman'], true))
                                    <button type="button" class="btn btn-warning btn-xs omcpInstanceAction" data-action="retire" data-url="{{ route('admin.nodes.omcp.instances.action', [$node->id, $instance->id]) }}">{{ $instance->retirement_job_id ? 'Check / retry retirement' : 'Retire (keep files)' }}</button>
                                    @endif
                                    @if ($instance->retirement_job_id)
                                    <form method="POST" action="{{ route('admin.nodes.omcp.instances.destroy', [$node->id, $instance->id]) }}" onsubmit="return confirm('Release RAM and port after verified retirement? Files and disk reservation remain.');">@csrf @method('DELETE')<button class="btn btn-primary btn-xs" type="submit" @disabled(!$canFinalize)>Finalize release</button></form>
                                    @elseif (!$instance->runtime_requested_at)
                                    <form method="POST" action="{{ route('admin.nodes.omcp.instances.destroy', [$node->id, $instance->id]) }}" onsubmit="return confirm('Release this reservation? No game files will be deleted.');">@csrf @method('DELETE')<button class="btn btn-danger btn-xs" type="submit">Release</button></form>
                                    @endif
                                    @else
                                    Retained on node; no runtime actions.
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="8">No reservations yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
@if ($instances->whereNull('retired_at')->whereNull('retirement_job_id')->isNotEmpty())
<div class="box box-primary">
    <div class="box-header with-border"><h3 class="box-title">Offline File Manager</h3></div>
    <div class="box-body">
        <p>Admin-only, requires stopped instance and local file opt-in. Text files up to 2 KiB; new/delete restricted to notes-*.txt. Do not put secrets in managed files.</p>
        <label for="fleetFileInstance">Instance</label>
        <select id="fleetFileInstance" class="form-control">
            @foreach ($instances->whereNull('retired_at')->whereNull('retirement_job_id') as $instance)
                <option value="{{ route('admin.nodes.omcp.instances.files', [$node->id, $instance->id]) }}">{{ $instance->name }} ({{ $instance->id }})</option>
            @endforeach
        </select>
        <label for="fleetFileName">File name</label>
        <input id="fleetFileName" class="form-control" maxlength="64" placeholder="notes-example.txt">
        <p id="fleetFileList" style="white-space:pre-wrap"></p>
        <textarea id="fleetFileText" class="form-control" rows="10" spellcheck="false" aria-label="Text file contents"></textarea>
        <label for="fleetFileUpload">Load local UTF-8 text into editor</label><input id="fleetFileUpload" type="file" accept=".txt,.yml,.yaml,text/plain">
        <div style="margin:10px 0">
            @foreach (['files'=>'List files','file_read'=>'Read','file_write'=>'Save existing','new'=>'Create notes file','file_delete'=>'Delete notes file','download'=>'Download editor text'] as $action => $label)
                <button type="button" class="btn btn-default fleetFileAction" data-action="{{ $action }}">{{ $label }}</button>
            @endforeach
        </div>
        <hr>
        <h4>Server properties</h4>
        <select id="fleetPropertyKey" class="form-control" aria-label="Property">
            @foreach (['difficulty','gamemode','pvp','white-list','allow-flight','spawn-monsters','hardcore','max-players','view-distance','simulation-distance'] as $key)
                <option value="{{ $key }}">{{ $key }}</option>
            @endforeach
        </select>
        <input id="fleetPropertyValue" class="form-control" maxlength="32" placeholder="New value (e.g. true, hard, 40)" aria-label="Property value">
        <button type="button" class="btn btn-primary fleetFileAction" data-action="property">Apply property</button>
        <p id="fleetFileStatus" role="status"></p>
    </div>
</div>
<div class="box box-primary">
    <div class="box-header with-border"><h3 class="box-title">Advanced server files</h3></div>
    <div class="box-body" id="omcpTree">
        <p>Admin only, offline. Enable --allow-fleet-advanced-files on an isolated runtime or a trusted native fleet with --allow-trusted-native-tools. Native mode is not tenant isolation. Paths are relative to the selected server above. Protected runtime files and links cannot be accessed. Text edits are limited to 2 KiB; file inspection and hash-checked mutations to 256 MiB. Empty directory deletion only.</p>
        <label for="omcpTreePath">Relative directory / file path</label>
        <input id="omcpTreePath" class="form-control" maxlength="512" placeholder="Leave blank to browse the server root">
        <div style="margin:10px 0">
            <button class="btn btn-default omcpTreeAction" type="button" data-action="list">Browse directory</button>
            <button class="btn btn-default omcpTreeAction" type="button" data-action="up">Parent</button>
            <button class="btn btn-default omcpTreeAction" type="button" data-action="next">Next page</button>
            <button class="btn btn-default omcpTreeAction" type="button" data-action="stat">Inspect</button>
            <button class="btn btn-default omcpTreeAction" type="button" data-action="read">Read text</button>
            <button class="btn btn-primary omcpTreeAction" type="button" data-action="mkdir">Create directory</button>
            <button class="btn btn-warning omcpTreeAction" type="button" data-action="rename">Rename / move</button>
            <button class="btn btn-danger omcpTreeAction" type="button" data-action="delete">Delete</button>
        </div>
        <div id="omcpTreeEntries"></div>
        <label for="omcpTreeDestination">Destination path for move</label>
        <input id="omcpTreeDestination" class="form-control" maxlength="512" placeholder="plugins/example.yml">
        <label for="omcpTreeText">UTF-8 text</label>
        <textarea id="omcpTreeText" class="form-control" rows="8" spellcheck="false"></textarea>
        <button class="btn btn-primary omcpTreeAction" type="button" data-action="write">Save inspected text file</button>
        <button class="btn btn-default omcpTreeAction" type="button" data-action="new">Create text file</button>
        <hr>
        <label for="omcpTreeBinary">Binary file transfer (up to 32 MiB)</label>
        <input type="file" id="omcpTreeBinary">
        <p>Enter the destination path above, including the new filename. Upload never overwrites. Inspect an existing file before exporting it.</p>
        <button type="button" class="btn btn-primary omcpTreeTransfer" data-direction="import">Upload new file</button>
        <button type="button" class="btn btn-default omcpTreeTransfer" data-direction="export">Download inspected file</button>
        <progress id="omcpTreeProgress" max="100" value="0" style="width:100%;margin-top:8px"></progress>
        <div id="omcpTreeDownload"></div>
        <pre id="omcpTreeStatus" role="status" style="white-space:pre-wrap;overflow-wrap:anywhere"></pre>
    </div>
</div>
@endif
@endsection

@section('footer-scripts')
    @parent
    <script>
        if ($.fn.select2) {
            $('#owner_id').select2({
                width:'100%', placeholder:'Search by email',
                ajax:{url:'{{ route('admin.users.json') }}',dataType:'json',delay:300,
                    data:params=>({'filter[email]':params.term||''}),
                    processResults:items=>({results:items.map(user=>({id:user.id,text:user.username+' · '+user.email}))})
                }, minimumInputLength:2
            });
        }
        const creationProgress=$('#omcpCreateProgress');
        if (creationProgress.length) {
            let attempts=0;
            function pollCreation(){
                $.getJSON(creationProgress.data('url')).done(job=>{
                    creationProgress.text('Minecraft installation: '+job.state+(job.result?' · '+job.result:''));
                    if(['queued','running'].includes(job.state)&&++attempts<260)setTimeout(pollCreation,5000);
                    else if(job.state==='succeeded')creationProgress.removeClass('alert-info').addClass('alert-success');
                    else if(['failed','expired'].includes(job.state))creationProgress.removeClass('alert-info').addClass('alert-danger');
                }).fail(()=>creationProgress.text('Installation status unavailable; check the instance controls.'));
            }pollCreation();
        }
        let loadedFile = null;
        $('#fleetFileInstance, #fleetFileName').on('change input', function () { loadedFile = null; });
        $('#fleetFileUpload').on('change', async function () {
            const file = this.files[0];
            if (!file) return;
            if (file.size > 2048) { $('#fleetFileStatus').text('Maximum 2048 bytes.'); return; }
            try {
                $('#fleetFileText').val(new TextDecoder('utf-8', {fatal:true}).decode(await file.arrayBuffer()));
                $('#fleetFileStatus').text('Local text loaded; not saved yet.');
            } catch (_) { $('#fleetFileStatus').text('Invalid UTF-8 file.'); }
        });
        $('.fleetFileAction').on('click', function () {
            const action = $(this).data('action');
            const url = $('#fleetFileInstance').val();
            const name = $('#fleetFileName').val();
            const text = $('#fleetFileText').val();
            const status = $('#fleetFileStatus');
            if (action === 'download') {
                const objectUrl = URL.createObjectURL(new Blob([text],{type:'text/plain;charset=utf-8'}));
                const link = document.createElement('a');
                link.href = objectUrl; link.download = /^[A-Za-z0-9_.-]{1,64}$/.test(name) ? name : 'omcp-text.txt';
                link.click(); setTimeout(() => URL.revokeObjectURL(objectUrl),1000); return;
            }
            const body = {action: action === 'new' ? 'file_write' : action};
            if (['file_read','file_write','file_delete','new'].includes(action)) body.file = name;
            if (action === 'file_write' || action === 'file_delete') {
                if (!loadedFile || loadedFile.url !== url || loadedFile.name !== name) { status.text('Read the exact file first.'); return; }
                body.expected = loadedFile.sha256;
            }
            if (action === 'new') body.expected = 'new';
            if (action === 'file_write' || action === 'new') {
                const bytes = new TextEncoder().encode(text);
                if (bytes.length > 2048) { status.text('Maximum 2048 bytes.'); return; }
                body.content_base64 = btoa(String.fromCharCode(...bytes));
            }
            if (action === 'file_delete' && !window.confirm('Delete this notes file?')) return;
            if (action === 'property') { body.key = $('#fleetPropertyKey').val(); body.value = $('#fleetPropertyValue').val(); }
            const controls = $('.fleetFileAction, #fleetFileInstance, #fleetFileName, #fleetFileText, #fleetFileUpload, #fleetPropertyKey, #fleetPropertyValue').prop('disabled',true);
            status.text('Queueing...');
            const finish = () => controls.prop('disabled',false);
            $.ajax({method:'POST',url:url,data:body,dataType:'json',headers:{'X-CSRF-TOKEN':'{{ csrf_token() }}'}})
                .done(function (data) {
                    const resultUrl = '{{ route('admin.nodes.omcp.diagnostic.result', [$node->id, 'JOB_ID']) }}'.replace('JOB_ID',encodeURIComponent(data.id));
                    let attempts = 0;
                    function pollFile() {
                        $.getJSON(resultUrl).done(function (job) {
                            status.text(job.state);
                            if ((job.state === 'queued' || job.state === 'running') && ++attempts < 50) { setTimeout(pollFile,5000); return; }
                            try {
                                if (job.state === 'succeeded') {
                                    const result = JSON.parse(job.result);
                                    if (result.files) $('#fleetFileList').text(result.files.join('\n') + (result.limited ? '\n(List limited)' : ''));
                                    if (action === 'file_read') {
                                        const bytes = Uint8Array.from(atob(result.content_base64), c => c.charCodeAt(0));
                                        $('#fleetFileText').val(new TextDecoder('utf-8',{fatal:true}).decode(bytes));
                                        loadedFile = {url:url,name:name,sha256:result.sha256};
                                    }
                                    if (result.saved) loadedFile = {url:url,name:name,sha256:result.sha256};
                                    if (result.deleted) { loadedFile = null; $('#fleetFileText').val(''); }
                                } else if (job.result) status.text(job.state + ': ' + job.result);
                            } catch (_) { status.text('Invalid job response.'); }
                            finish();
                        }).fail(function () { status.text('Result unavailable.'); finish(); });
                    }
                    pollFile();
                }).fail(function (xhr) { status.text(xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : 'File action failed.'); finish(); });
        });
        (function () {
            let inspected = null, page = null, busy = false;
            const path = $('#omcpTreePath'), status = $('#omcpTreeStatus');
            $('#fleetFileInstance, #omcpTreePath').on('change input', () => { inspected = null; page = null; });
            function join(parent, name) { return parent ? parent + '/' + name : name; }
            function render(data, parent, url) {
                const list = $('#omcpTreeEntries').empty();
                data.entries.forEach(entry => {
                    const line = $('<div>').addClass('well well-sm');
                    $('<button type="button">').addClass('btn btn-link omcpTreeEntry').text(entry.name).on('click', () => {
                        if (busy) return;
                        path.val(join(parent, entry.name)).trigger('change');
                        if (entry.kind === 'directory') submit('list');
                        else if (entry.kind === 'file') submit('stat');
                    }).appendTo(line);
                    $('<span>').text(' · ' + entry.kind + (entry.kind === 'file' ? ' · ' + entry.bytes + ' bytes' : '')).appendTo(line);
                    line.appendTo(list);
                });
                if (!data.entries.length) list.text('No accessible entries.');
                page = {url, parent, next:data.next_offset};
            }
            function submit(action) {
                if (busy) return;
                const url = $('#fleetFileInstance').val();
                const name = path.val();
                if (!url) return;
                if (action === 'up') {
                    path.val(name.split('/').slice(0,-1).join('/')).trigger('change'); submit('list'); return;
                }
                const body = {action:'file_tree_' + (action === 'next' ? 'list' : action === 'new' ? 'write' : action), file:name};
                if (action === 'next') {
                    if (!page || page.url !== url || page.parent !== name || page.next < 0) {status.text('No next page.');return;}
                    body.offset = page.next;
                }
                if (['write','delete','rename'].includes(action)) {
                    if (!inspected || inspected.url !== url || inspected.name !== name || (action === 'write' && !inspected.text)) {status.text('Read or inspect the exact path first.');return;}
                    body.expected = inspected.sha256;
                }
                if (action === 'new') body.expected = 'new';
                if (action === 'write' || action === 'new') {
                    const bytes = new TextEncoder().encode($('#omcpTreeText').val());
                    if (bytes.length > 2048) {status.text('Text limit: 2048 bytes.');return;}
                    body.content_base64 = btoa(String.fromCharCode(...bytes));
                }
                if (action === 'rename') body.destination = $('#omcpTreeDestination').val();
                if (['write','new','mkdir','delete','rename'].includes(action)) {
                    if (!window.confirm('Apply this offline file operation to the selected server?')) return;
                    body.confirmed = 1;
                }
                busy=true;
                const controls = $('#omcpTree input, #omcpTree textarea, .omcpTreeAction, .omcpTreeEntry, #fleetFileInstance').prop('disabled', true);
                status.text('Queueing...');
                const finish = () => {busy=false;controls.prop('disabled', false);};
                $.ajax({method:'POST',url,data:body,dataType:'json',headers:{'X-CSRF-TOKEN':'{{ csrf_token() }}'}})
                    .done(data => {
                        const resultUrl = '{{ route('admin.nodes.omcp.diagnostic.result', [$node->id, 'JOB_ID']) }}'.replace('JOB_ID',encodeURIComponent(data.id));
                        let attempts=0;
                        function poll() {
                            $.getJSON(resultUrl).done(job => {
                                status.text(job.state + ': ' + (job.result || ''));
                                if (['queued','running'].includes(job.state) && ++attempts < 50) {setTimeout(poll,4000);return;}
                                try {
                                    if (job.state === 'succeeded') {
                                        const result=JSON.parse(job.result);
                                        if (body.action === 'file_tree_list') render(result,name,url);
                                        if (body.action === 'file_tree_stat' || body.action === 'file_tree_read') {
                                            inspected={url,name,sha256:result.sha256,text:body.action==='file_tree_read'};
                                            if (inspected.text) {
                                                $('#omcpTreeText').val(new TextDecoder('utf-8',{fatal:true}).decode(Uint8Array.from(atob(result.content_base64),c=>c.charCodeAt(0))));
                                                status.text('Text loaded · SHA-256: ' + result.sha256);
                                            }
                                        } else if (body.action !== 'file_tree_list') {inspected=null;page=null;}
                                    }
                                } catch (_) {status.text('Invalid file response.');}
                                finish();
                            }).fail(()=>{status.text('Job result unavailable.');finish();});
                        }
                        poll();
                    }).fail(xhr=>{status.text(xhr.responseJSON?.message || 'File operation rejected.');finish();});
            }
            $('.omcpTreeAction').on('click', function () {submit($(this).data('action'));});
            $('.omcpTreeTransfer').on('click', function () {
                if (busy) return;
                const direction=$(this).data('direction'), url=$('#fleetFileInstance').val(), name=path.val();
                if (!url || !name) {status.text('Choose a server-relative file path.');return;}
                const body=new FormData();
                body.append('direction',direction);body.append('file',name);body.append('confirmed','1');
                if(direction==='import'){
                    const file=$('#omcpTreeBinary')[0].files[0];
                    if(!file||!file.size||file.size>33554432){status.text('Choose a nonempty file up to 32 MiB.');return;}
                    if(!window.confirm('Upload a new file to '+name+'? Existing files will not be overwritten.'))return;
                    body.append('upload',file);
                }else{
                    if(!inspected||inspected.url!==url||inspected.name!==name||!/^[a-f0-9]{64}$/.test(inspected.sha256)){status.text('Inspect the exact regular file first.');return;}
                    body.append('expected',inspected.sha256);
                }
                busy=true;const controls=$('#omcpTree input, #omcpTree textarea, .omcpTreeAction, .omcpTreeEntry, .omcpTreeTransfer, #fleetFileInstance').prop('disabled',true);
                const progress=$('#omcpTreeProgress').val(0), download=$('#omcpTreeDownload').empty();
                const finish=()=>{busy=false;controls.prop('disabled',false);};
                status.text('Submitting verified file transfer...');
                $.ajax({method:'POST',url:url+'/transfer',data:body,processData:false,contentType:false,dataType:'json',headers:{'X-CSRF-TOKEN':'{{ csrf_token() }}'},
                    xhr:function(){const xhr=$.ajaxSettings.xhr();if(xhr.upload)xhr.upload.addEventListener('progress',e=>{if(e.lengthComputable)progress.val(Math.round(100*e.loaded/e.total));});return xhr;}
                }).done(data=>{
                    let attempts=0;
                    const resultUrl='{{ route('admin.nodes.omcp.diagnostic.result', [$node->id, 'JOB_ID']) }}'.replace('JOB_ID',encodeURIComponent(data.id));
                    function poll(){
                        $.getJSON(resultUrl).done(job=>{
                            status.text(job.state+': '+(job.result||''));
                            if(['queued','running'].includes(job.state)&&++attempts<300){setTimeout(poll,4000);return;}
                            if(job.state==='succeeded'){
                                progress.val(100);
                                if(direction==='export') $('<a>').addClass('btn btn-success').attr('href',url+'/transfer/'+encodeURIComponent(data.id)).text('Download verified file (expires in one hour)').appendTo(download);
                                inspected=null;page=null;
                            }
                            finish();
                        }).fail(()=>{status.text('Transfer result unavailable.');finish();});
                    }poll();
                }).fail(xhr=>{status.text(xhr.responseJSON?.message||'File transfer rejected.');finish();});
            });
        })();
        $('.omcpInstanceAction').on('click', function () {
            const action = $(this).data('action');
            if (action === 'install' && !$('#fleetEula').prop('checked')) {
                $('#fleetOutput').text('Read and accept the EULA first.');
                return;
            }
            if (action === 'kill' && !window.confirm('Force stop? Unsaved changes may be lost.')) return;
            const commandInput = $(this).closest('td').find('.omcpFleetCommand');
            const body = {action: action, accept_eula: $('#fleetEula').prop('checked') ? 1 : 0};
            if (action === 'retire') {
                if (!window.confirm('Retire this stopped container permanently? World files stay on the node. RAM and port release requires a second confirmation.')) return;
                body.confirm_retire = 1;
            }
            if (action === 'command') {
                body.command = commandInput.val();
                if (!body.command || !body.command.trim()) return;
            }
            const controls = $('.omcpInstanceAction').prop('disabled', true);
            const output = $('#fleetOutput').text('Queueing ' + action + ' for ' + $(this).closest('tr').find('td:first').text().trim() + '...');
            $.ajax({method:'POST',url:$(this).data('url'),data:body,dataType:'json',headers:{'X-CSRF-TOKEN':'{{ csrf_token() }}'}})
                .done(function (data) {
                    if (action === 'command') commandInput.val('');
                    const url = '{{ route('admin.nodes.omcp.diagnostic.result', [$node->id, 'JOB_ID']) }}'.replace('JOB_ID', encodeURIComponent(data.id));
                    let attempts = 0;
                    function poll() {
                        $.getJSON(url).done(function (job) {
                            output.text(job.state + (job.result ? '\n' + job.result : ''));
                            if ((job.state === 'queued' || job.state === 'running') && ++attempts < 270) setTimeout(poll,5000);
                            else if (action === 'retire') { window.location.reload(); }
                            else controls.prop('disabled',false);
                        }).fail(function () { output.text('Job result unavailable.'); controls.prop('disabled',false); });
                    }
                    poll();
                }).fail(function (xhr) { output.text(xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : 'Action failed.'); controls.prop('disabled',false); });
        });
    </script>
@endsection
