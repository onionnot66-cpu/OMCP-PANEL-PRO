<?php

namespace Pterodactyl\Http\Controllers\Api\Client;

use Illuminate\Http\Request;
use Pterodactyl\Http\Controllers\Controller;
use Pterodactyl\Services\Omcp\InstanceRegistry;

class OmcpInstanceController extends Controller
{
    public function index(Request $request, InstanceRegistry $registry)
    {
        $owner = $request->user()->id;
        $page = $registry->forOwner($owner);
        $routes = \Illuminate\Support\Facades\DB::table('omcp_game_routes')->whereIn('instance_id', $page->getCollection()->pluck('id'))->get()->keyBy('instance_id');
        $sftp = app(\Pterodactyl\Services\Omcp\SftpAccess::class)->ownerAccess((int) $owner, $page->getCollection()->pluck('id')->all());
        $page->through(static function ($row) use ($owner, $routes, $sftp) {
            $access = $sftp[$row->id] ?? null;
            $row->sftp = $access ? ['host' => $access->host, 'port' => $access->port, 'username' => $access->username, 'fingerprint' => $access->fingerprint] : null;
            $route = $routes->get($row->id);
            if ($route) {
                $host = $route->dns_state === 'published' ? $route->hostname : $route->endpoint_host;
                $row->game_address = $route->dns_state === 'published' && $route->srv_published ? $host : (str_contains($host, ':') ? '[' . $host . ']' : $host) . ':' . $route->endpoint_port;
            } else {
                $row->game_address = null;
            }
            $row->controls_enabled = (int) $row->control_owner_id === (int) $owner && $row->control_grant_id && !$row->retirement_job_id;
            unset($row->control_owner_id, $row->control_grant_id, $row->retirement_job_id);
            return $row;
        });
        return response()->json($page)->header('Cache-Control', 'no-store');
    }
    public function action(Request $request, string $instance, InstanceRegistry $registry, \Pterodactyl\Services\Omcp\JobService $jobs)
    {
        $owner = (int) $request->user()->id;
        $row = \Illuminate\Support\Facades\DB::table('omcp_instances')->where('id', $instance)->where('owner_id', $owner)->whereNull('retired_at')->first();
        abort_unless($row, 404);
        $data = $request->validate(['action' => 'required|in:start,stop,restart,status,metrics,console,command', 'command' => 'required_if:action,command|nullable|string|max:256', 'generation' => 'sometimes|uuid']);
        $extra = [];
        if ($data['action'] === 'command') {
            abort_unless(\Pterodactyl\Services\Omcp\ConsoleCommand::allowed($data['command']), 422, 'Unsupported command.');
            $extra['command'] = $data['command'];
            if (isset($data['generation'])) {
                $extra['expected_grant'] = $data['generation'];
            }
        }
        $id = $registry->dispatch($row->node_id, $instance, $data['action'], false, $jobs, $extra, $owner);
        return response()->json(['id' => $id], 202)->header('Cache-Control', 'no-store');
    }

    public function liveConsole(Request $request, string $instance, \Pterodactyl\Services\Omcp\LiveConsole $console)
    {
        return response()->json($console->read((int) $request->user()->id, $instance))->header('Cache-Control', 'private, no-store');
    }

    public function result(Request $request, string $instance, string $job, \Pterodactyl\Services\Omcp\OwnerControls $controls)
    {
        return response()->json($controls->result((int) $request->user()->id, $instance, $job))->header('Cache-Control', 'no-store');
    }
}
