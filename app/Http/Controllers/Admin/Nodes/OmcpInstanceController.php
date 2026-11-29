<?php

namespace Pterodactyl\Http\Controllers\Admin\Nodes;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Node;
use Pterodactyl\Http\Controllers\Controller;
use Pterodactyl\Services\Omcp\InstanceRegistry;

class OmcpInstanceController extends Controller
{
    public function index(Node $node)
    {
        $instances = DB::table('omcp_instances')->where('node_id', $node->id)->orderBy('name')->get();
        $retirementJobs = DB::table('omcp_jobs')->where('node_id', $node->id)
            ->whereIn('id', $instances->pluck('retirement_job_id')->filter()->all())
            ->select(['id', 'state', 'result', 'expires_at'])->get()->keyBy('id');
        $connection = DB::table('omcp_connections')->where('node_id', $node->id)->first();
        $caps = json_decode($connection->capabilities ?? '{}', true) ?: [];
        $connectorRuntime = $caps['runtime'] ?? null;
        $liveCreate = !empty($caps['fleet_live_manifest']) && !empty($caps['fleet_provision'])
            && $connection->last_seen_at && \Illuminate\Support\Carbon::parse($connection->last_seen_at)->gt(now()->subSeconds(90));
        $nativeTools = $connectorRuntime === 'native' && !empty($caps['fleet_trusted_native_tools']);
        $selectedOwner = old('owner_id') ? \Pterodactyl\Models\User::query()->find((int) old('owner_id')) : null;
        return view('admin.nodes.view.omcp-instances', compact('node', 'instances', 'retirementJobs', 'connectorRuntime', 'liveCreate', 'nativeTools', 'selectedOwner'));
    }

    public function store(Request $request, Node $node, InstanceRegistry $registry, \Pterodactyl\Services\Omcp\JobService $jobs)
    {
        $request->validate(['install_now' => 'sometimes|boolean', 'accept_eula' => 'required_if:install_now,1|nullable|accepted']);
        $install = $request->boolean('install_now');
        abort_unless(!$install || $request->boolean('accept_eula'), 422, 'Explicit Minecraft EULA acceptance required.');
        $input = $request->only(['owner_id', 'name', 'runtime', 'software', 'version', 'port', 'memory_mib', 'disk_mib']);
        $job = DB::transaction(function () use ($node, $registry, $jobs, $input, $install) {
            $id = $registry->reserve($node->id, $input);
            if (!$install) {
                return null;
            }
            $connection = DB::table('omcp_connections')->where('node_id', $node->id)->lockForUpdate()->first();
            $caps = json_decode($connection->capabilities ?? '{}', true) ?: [];
            abort_unless(!empty($caps['fleet_live_manifest']) && !empty($caps['fleet_provision']), 409, 'Start an updated connector with live manifest sync and provisioning, or reserve without installation.');
            return $registry->dispatch($node->id, $id, 'install', true, $jobs);
        });
        return redirect()->route('admin.nodes.omcp.instances', $node->id)->with('omcp_install_job', $job);
    }

    public function action(Request $request, Node $node, string $instance, InstanceRegistry $registry, \Pterodactyl\Services\Omcp\JobService $jobs)
    {
        $data = $request->validate(['action' => 'required|in:install,start,stop,restart,kill,status,console,metrics,command,retire', 'accept_eula' => 'sometimes|boolean', 'command' => 'required_if:action,command|nullable|string|max:256', 'confirm_retire' => 'sometimes|accepted']);
        if ($data['action'] === 'retire') {
            abort_unless($request->boolean('confirm_retire'), 422, 'Explicit retirement confirmation required.');
        }
        $extra = [];
        if ($data['action'] === 'command') {
            abort_unless(\Pterodactyl\Services\Omcp\ConsoleCommand::allowed($data['command']), 422, 'Unsupported Minecraft command.');
            $extra['command'] = $data['command'];
        }
        $id = $registry->dispatch($node->id, $instance, $data['action'], (bool) ($data['accept_eula'] ?? false), $jobs, $extra);
        return response()->json(['id' => $id], 202)->header('Cache-Control', 'no-store');
    }

    public function files(Request $request, Node $node, string $instance, InstanceRegistry $registry, \Pterodactyl\Services\Omcp\JobService $jobs)
    {
        if (str_starts_with((string) $request->input('action'), 'file_tree_')) {
            $data = $request->validate([
                'action' => 'required|in:file_tree_list,file_tree_stat,file_tree_read,file_tree_write,file_tree_mkdir,file_tree_delete,file_tree_rename',
                'file' => 'required_unless:action,file_tree_list|nullable|string|max:512',
                'destination' => 'required_if:action,file_tree_rename|nullable|string|max:512',
                'offset' => 'sometimes|integer|min:0|max:8192',
                'content_base64' => 'nullable|string|max:2732',
                'expected' => ['required_if:action,file_tree_write,file_tree_delete,file_tree_rename', 'nullable', 'regex:/\\A(?:new|directory|[a-f0-9]{64})\\z/'],
                'confirmed' => 'required_if:action,file_tree_write,file_tree_mkdir,file_tree_delete,file_tree_rename|nullable|accepted',
            ]);
            if ($data['action'] === 'file_tree_write') {
                $data['content_base64'] = $data['content_base64'] ?? '';
                $decoded = base64_decode($data['content_base64'], true);
                abort_if($decoded === false || strlen($decoded) > 2048 || !mb_check_encoding($decoded, 'UTF-8'), 422, 'Only UTF-8 text up to 2048 bytes is supported.');
            }
            // Cast form-encoded pagination integers for the connector's typed payload.
            if (isset($data['offset'])) {
                $data['offset'] = (int) $data['offset'];
            }
            $id = $registry->dispatch($node->id, $instance, $data['action'], false, $jobs, array_filter($data, static fn ($v) => $v !== null));
            return response()->json(['id' => $id], 202)->header('Cache-Control', 'no-store');
        }
        $data = $request->validate([
            'action' => 'required|in:files,file_read,file_write,file_delete,property',
            'file' => ['required_if:action,file_read,file_write,file_delete', 'nullable', 'string', 'max:64', 'regex:/\A(?:bukkit\.yml|spigot\.yml|commands\.yml|paper\.yml|notes-[A-Za-z0-9_-]{1,48}\.txt)\z/'],
            'content_base64' => 'nullable|string|max:2732',
            'expected' => ['required_if:action,file_write,file_delete', 'nullable', 'regex:/\A(?:new|[a-f0-9]{64})\z/'],
            'key' => 'required_if:action,property|nullable|in:difficulty,gamemode,pvp,white-list,allow-flight,spawn-monsters,hardcore,max-players,view-distance,simulation-distance',
            'value' => 'required_if:action,property|nullable|string|max:32',
        ]);
        if ($data['action'] === 'file_write') {
            $data['content_base64'] = $data['content_base64'] ?? '';
            $decoded = base64_decode($data['content_base64'], true);
            abort_if($decoded === false || strlen($decoded) > 2048 || !mb_check_encoding($decoded, 'UTF-8'), 422, 'Only UTF-8 text up to 2048 bytes is supported.');
        }
        // Avoid null values for the connector's typed string fields.
        $extra = array_filter($data, static fn ($v) => $v !== null);
        $id = $registry->dispatch($node->id, $instance, $data['action'], false, $jobs, $extra);
        return response()->json(['id' => $id], 202)->header('Cache-Control', 'no-store');
    }

    public function fileTransfer(Request $request, Node $node, string $instance, \Pterodactyl\Services\Omcp\TransferService $transfers)
    {
        $data = $request->validate([
            'direction' => 'required|in:import,export',
            'file' => 'required|string|max:512',
            'expected' => ['required_if:direction,export', 'nullable', 'regex:/\\A[a-f0-9]{64}\\z/'],
            'upload' => 'required_if:direction,import|nullable|file|max:32768',
            'confirmed' => 'required|accepted',
        ]);
        $source = null;
        try {
            if ($data['direction'] === 'import') {
                $source = fopen($request->file('upload')->getRealPath(), 'rb');
                abort_unless(is_resource($source), 422);
            }
            $job = $transfers->queue($node->id, $instance, $data['direction'], array_filter([
                'file' => $data['file'], 'expected' => $data['expected'] ?? null,
            ], static fn ($value) => $value !== null), $source, 'file_tree');
            return response()->json(['id' => $job], 202)->header('Cache-Control', 'no-store');
        } finally {
            if (is_resource($source)) {
                fclose($source);
            }
        }
    }

    public function fileDownload(Node $node, string $instance, string $job, \Pterodactyl\Services\Omcp\TransferService $transfers)
    {
        return $transfers->downloadExport($node->id, $instance, $job, 'file_tree');
    }

    public function controls(Request $request, Node $node, string $instance, \Pterodactyl\Services\Omcp\OwnerControls $controls)
    {
        $data = $request->validate(['enabled' => 'required|boolean']);
        if ($data['enabled']) {
            abort_unless($request->boolean('trusted_confirmed'), 422, 'Confirm that the owner and workload are trusted.');
        }
        $controls->grant($node->id, $instance, (bool) $data['enabled']);
        return redirect()->route('admin.nodes.omcp.instances', $node->id);
    }

    public function destroy(Node $node, string $instance, InstanceRegistry $registry)
    {
        $registry->release($node->id, $instance);
        return redirect()->route('admin.nodes.omcp.instances', $node->id);
    }
}
