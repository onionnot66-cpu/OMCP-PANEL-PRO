<?php

namespace Pterodactyl\Http\Controllers\Admin\Nodes;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Http\Controllers\Controller;
use Pterodactyl\Models\Node;
use Pterodactyl\Services\Omcp\SftpAccess;

class OmcpSftpController extends Controller
{
    public function index(Node $node, string $instance)
    {
        $row = DB::table('omcp_instances')->where('node_id', $node->id)->where('id', $instance)->whereNull('retired_at')->first();
        abort_unless($row, 404);
        return view('admin.nodes.view.omcp-sftp', ['node' => $node, 'instance' => $row, 'username' => SftpAccess::username($instance),
            'access' => DB::table('omcp_sftp_access')->where('instance_id', $instance)->first()]);
    }

    public function transfer(Request $request, Node $node, string $instance, \Pterodactyl\Services\Omcp\InstanceRegistry $registry, \Pterodactyl\Services\Omcp\JobService $jobs)
    {
        $data = $request->validate([
            'action' => 'required|in:world_sftp_import,world_sftp_export',
            'file' => ['required_if:action,world_sftp_import','nullable','regex:/\A[A-Za-z0-9][A-Za-z0-9_-]{0,47}\.zip\z/'],
            'world' => ['required_if:action,world_sftp_import','nullable','regex:/\A[A-Za-z0-9][A-Za-z0-9_-]{0,47}\z/'],
            'transfer_sha256' => ['required_if:action,world_sftp_import','nullable','regex:/\A[a-f0-9]{64}\z/'],
            'backup_id' => 'required_if:action,world_sftp_export|nullable|uuid',
            'backup_sha256' => ['required_if:action,world_sftp_export','nullable','regex:/\A[a-f0-9]{64}\z/'],
            'confirmed' => 'required|accepted',
        ]);
        $id = $registry->dispatch($node->id, $instance, $data['action'], false, $jobs, array_filter($data, static fn ($v) => $v !== null));
        return response()->json(['id' => $id], 202)->header('Cache-Control', 'no-store');
    }

    public function action(Request $request, Node $node, string $instance, SftpAccess $service)
    {
        $data = $request->validate(['action' => 'required|in:register,clear', 'host' => 'required_if:action,register|nullable|string|max:253',
            'port' => 'required_if:action,register|nullable|integer|min:1024|max:65535',
            'fingerprint' => 'required_if:action,register|nullable|string|max:64', 'confirmed' => 'required|accepted']);
        if ($data['action'] === 'register') {
            $service->register($node->id, $instance, $data['host'], (int) $data['port'], $data['fingerprint']);
        } else {
            $service->clear($node->id, $instance);
        }
        return redirect()->route('admin.nodes.omcp.instances.sftp', [$node->id, $instance]);
    }
}
