<?php

namespace Pterodactyl\Http\Controllers\Admin\Nodes;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Http\Controllers\Controller;
use Pterodactyl\Models\Node;
use Pterodactyl\Services\Omcp\InstanceRegistry;
use Pterodactyl\Services\Omcp\JobService;

class OmcpWorldController extends Controller
{
    private function instance(Node $node, string $id): object
    {
        $row = DB::table('omcp_instances')->where('node_id', $node->id)->where('id', $id)->whereNull('retired_at')->whereNull('retirement_job_id')->first();
        abort_unless($row, 404);
        $caps = json_decode(DB::table('omcp_connections')->where('node_id', $node->id)->value('capabilities') ?? '{}', true) ?: [];
        abort_unless(in_array($row->runtime, ['docker', 'podman'], true) || ($row->runtime === 'native' && ($caps['runtime'] ?? null) === 'native' && !empty($caps['fleet_trusted_native_tools'])), 409, 'World management requires an isolated reservation or explicit trusted native tools.');
        return $row;
    }

    public function index(Node $node, string $instance)
    {
        return view('admin.nodes.view.omcp-worlds', ['node' => $node, 'instance' => $this->instance($node, $instance)]);
    }

    public function transfer(Request $request, Node $node, string $instance, \Pterodactyl\Services\Omcp\TransferService $transfers)
    {
        $this->instance($node, $instance);
        $data = $request->validate([
            'direction' => 'required|in:import,export',
            'world' => ['required_if:direction,import', 'nullable', 'regex:/\A[A-Za-z0-9][A-Za-z0-9_-]{0,47}\z/'],
            'backup_id' => 'required_if:direction,export|nullable|uuid',
            'backup_sha256' => ['required_if:direction,export', 'nullable', 'regex:/\A[a-f0-9]{64}\z/'],
            'archive' => 'required_if:direction,import|nullable|file|max:32768',
            'confirmed' => 'required|accepted',
        ]);
        $stream = null;
        try {
            if ($data['direction'] === 'import') {
                $stream = fopen($request->file('archive')->getRealPath(), 'rb');
                abort_unless(is_resource($stream), 422);
            }
            $job = $transfers->queue($node->id, $instance, $data['direction'],
                array_filter(array_intersect_key($data, array_flip(['world', 'backup_id', 'backup_sha256'])), static fn ($v) => $v !== null), $stream);
            return response()->json(['id' => $job], 202)->header('Cache-Control', 'no-store');
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    public function beginUpload(Request $request, Node $node, string $instance, \Pterodactyl\Services\Omcp\TransferService $transfers)
    {
        $this->instance($node, $instance);
        $data = $request->validate(['world' => ['required', 'regex:/\A[A-Za-z0-9][A-Za-z0-9_-]{0,47}\z/'],
            'bytes' => 'required|integer|min:1|max:268435456', 'hashes' => 'required|array|min:1|max:256',
            'hashes.*' => ['required', 'regex:/\A[a-f0-9]{64}\z/'], 'confirmed' => 'required|accepted']);
        return response()->json($transfers->beginUpload((int) $request->user()->id, $node->id, $instance, $data['world'], (int) $data['bytes'], $data['hashes']))->header('Cache-Control', 'no-store');
    }

    public function chunk(Request $request, Node $node, string $instance, string $upload, \Pterodactyl\Services\Omcp\TransferService $transfers)
    {
        $this->instance($node, $instance);
        $offset = $request->header('X-OMCP-Offset');
        abort_unless(is_string($offset) && preg_match('/\A[0-9]{1,9}\z/', $offset)
            && $request->header('Content-Type') === 'application/octet-stream', 422);
        $source = $request->getContent(true);
        try {
            $bytes = stream_get_contents($source, $transfers::CHUNK + 1);
            abort_unless(is_string($bytes) && strlen($bytes) <= $transfers::CHUNK, 413);
        } finally { fclose($source); }
        $received = $transfers->appendChunk((int) $request->user()->id, $node->id, $instance, $upload, (int) $offset, $bytes);
        return response()->json(['offset' => $received])->header('Cache-Control', 'no-store');
    }

    public function finishUpload(Request $request, Node $node, string $instance, string $upload, \Pterodactyl\Services\Omcp\TransferService $transfers)
    {
        $this->instance($node, $instance);
        return response()->json(['id' => $transfers->finishUpload((int) $request->user()->id, $node->id, $instance, $upload)], 202)->header('Cache-Control', 'no-store');
    }

    public function cancelUpload(Request $request, Node $node, string $instance, string $upload, \Pterodactyl\Services\Omcp\TransferService $transfers)
    {
        $this->instance($node, $instance);
        $transfers->cancelUpload((int) $request->user()->id, $node->id, $instance, $upload);
        return response()->noContent();
    }

    public function download(Node $node, string $instance, string $job, \Pterodactyl\Services\Omcp\TransferService $transfers)
    {
        $this->instance($node, $instance);
        return $transfers->downloadExport($node->id, $instance, $job);
    }

    public function action(Request $request, Node $node, string $instance, InstanceRegistry $registry, JobService $jobs)
    {
        $this->instance($node, $instance);
        $data = $request->validate([
            'action' => 'required|in:world_list,world_backup_list,world_backup,world_restore,world_activate,world_full_backup_list,world_full_backup,world_full_restore',
            'world' => ['required_if:action,world_backup,world_restore,world_activate', 'nullable', 'regex:/\A[A-Za-z0-9][A-Za-z0-9_-]{0,47}\z/'],
            'backup_id' => 'required_if:action,world_restore,world_full_restore|nullable|uuid',
            'backup_sha256' => ['required_if:action,world_restore,world_full_restore', 'nullable', 'regex:/\A[a-f0-9]{64}\z/'],
        ]);
        if (!in_array($data['action'], ['world_list', 'world_backup_list', 'world_full_backup_list'], true)) {
            abort_unless($request->boolean('confirmed'), 422, 'Explicit world operation confirmation required.');
        }
        $job = $registry->dispatch($node->id, $instance, $data['action'], false, $jobs, array_filter($data, static fn ($v) => $v !== null));
        return response()->json(['id' => $job], 202)->header('Cache-Control', 'no-store');
    }
}
