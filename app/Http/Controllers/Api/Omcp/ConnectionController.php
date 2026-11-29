<?php

namespace Pterodactyl\Http\Controllers\Api\Omcp;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Http\Controllers\Controller;

class ConnectionController extends Controller
{
    public function enroll(Request $request): JsonResponse
    {
        $data = $request->validate(['node_id' => 'required|integer|min:1']);
        $token = $this->token($request);
        $credential = bin2hex(random_bytes(32));

        // One atomic conditional write consumes the token; simultaneous replay cannot succeed.
        $updated = DB::table('omcp_connections')
            ->where('node_id', $data['node_id'])
            ->where('enrollment_hash', hash('sha256', $token))
            ->where('enrollment_expires_at', '>', now())
            ->whereNull('credential_hash')
            ->update([
                'enrollment_hash' => null,
                'enrollment_expires_at' => null,
                'credential_hash' => hash('sha256', $credential),
                'updated_at' => now(),
            ]);

        abort_unless($updated === 1, 401, 'Invalid or expired enrollment.');
        return response()->json(['credential' => $credential])->header('Cache-Control', 'no-store');
    }

    public function manifest(Request $request): JsonResponse
    {
        $token = $this->token($request);
        $data = $request->validate(['node_id' => 'required|integer|min:1', 'runtime' => 'required|in:native,podman,docker']);
        $entries = DB::transaction(function () use ($data, $token) {
            $node = \Pterodactyl\Models\Node::query()->whereKey($data['node_id'])->lockForUpdate()->first();
            $record = DB::table('omcp_connections')->where('node_id', $data['node_id'])->lockForUpdate()->first();
            abort_unless($node && $record && $record->credential_hash && hash_equals($record->credential_hash, hash('sha256', $token)), 401);
            abort_if(DB::table('servers')->where('node_id', $node->id)->exists(), 409, 'Use a dedicated OMCP node.');
            $rows = DB::table('omcp_instances')->where('node_id', $node->id)->whereNull('retired_at')->orderBy('id')->limit(33)->get();
            abort_if($rows->count() > 32, 409, 'Fleet exceeds supported instance count.');
            return $rows->map(function ($row) use ($data) {
                abort_if($row->runtime !== null && $row->runtime !== $data['runtime'], 409, 'Reservation runtime mismatch.');
                return ['id' => $row->id, 'memory_mib' => (int) $row->memory_mib, 'port' => (int) $row->port];
            })->values()->all();
        });
        return response()->json(['entries' => $entries])->header('Cache-Control', 'no-store');
    }

    public function heartbeat(Request $request): JsonResponse
    {
        $token = $this->token($request);
        $data = $request->validate([
            'node_id' => 'required|integer|min:1',
            'runtime' => 'sometimes|in:none,native,podman,docker',
            'capabilities' => 'required|array:os,arch,cpus,root,docker_cli,systemd_cli,java_cli,native_enabled,native_provision,native_console_input,fleet_enabled,fleet_provision,fleet_files,fleet_console_input,fleet_retire,fleet_owner_controls,fleet_plugins,fleet_worlds,fleet_versions,fleet_modpacks,fleet_modpack_install,fleet_live_console,fleet_sftp_bridge,fleet_full_backups,fleet_advanced_files,fleet_live_manifest,fleet_trusted_native_tools,fleet_binary_files',
            'capabilities.os' => 'required|string|max:32',
            'capabilities.arch' => 'required|string|max:32',
            'capabilities.cpus' => 'required|integer|min:1|max:65536',
            'capabilities.root' => 'required|boolean',
            'capabilities.docker_cli' => 'required|boolean',
            'capabilities.systemd_cli' => 'required|boolean',
            'capabilities.java_cli' => 'required|boolean',
            'capabilities.native_enabled' => 'sometimes|boolean',
            'capabilities.native_provision' => 'sometimes|boolean',
            'capabilities.native_console_input' => 'sometimes|boolean',
            'capabilities.fleet_enabled' => 'sometimes|boolean',
            'capabilities.fleet_provision' => 'sometimes|boolean',
            'capabilities.fleet_files' => 'sometimes|boolean',
            'capabilities.fleet_console_input' => 'sometimes|boolean',
            'capabilities.fleet_retire' => 'sometimes|boolean',
            'capabilities.fleet_owner_controls' => 'sometimes|boolean',
            'capabilities.fleet_plugins' => 'sometimes|boolean',
            'capabilities.fleet_trusted_native_tools' => 'sometimes|boolean',
            'capabilities.fleet_binary_files' => 'sometimes|boolean',
            'capabilities.fleet_live_manifest' => 'sometimes|boolean',
            'capabilities.fleet_advanced_files' => 'sometimes|boolean',
            'capabilities.fleet_full_backups' => 'sometimes|boolean',
            'capabilities.fleet_worlds' => 'sometimes|boolean',
            'capabilities.fleet_sftp_bridge' => 'sometimes|boolean',
            'capabilities.fleet_versions' => 'sometimes|boolean',
            'capabilities.fleet_modpack_install' => 'sometimes|boolean',
            'capabilities.fleet_modpacks' => 'sometimes|boolean',
            'capabilities.fleet_live_console' => 'sometimes|boolean',
            'fleet_console' => 'sometimes|array|max:32',
            'fleet_console.*' => 'required|array:instance_id,generation,output',
            'fleet_console.*.generation' => 'required|uuid',
            'fleet_console.*.instance_id' => 'required|uuid|distinct',
            'fleet_console.*.output' => 'required|string|max:3500',
            'telemetry' => 'sometimes|array:console,metrics',
            'telemetry.console' => 'required_with:telemetry|string|max:3500',
            'telemetry.metrics' => 'required_with:telemetry|array:process_running,java_heap_limit_mib,filesystem_available_bytes,filesystem_capacity_bytes,java_rss_bytes,cpu_host_percent',
            'telemetry.metrics.process_running' => 'required_with:telemetry|boolean',
            'telemetry.metrics.java_heap_limit_mib' => 'required_with:telemetry|integer|min:128|max:1048576',
            'telemetry.metrics.filesystem_available_bytes' => 'sometimes|integer|min:0',
            'telemetry.metrics.filesystem_capacity_bytes' => 'sometimes|integer|min:0',
            'telemetry.metrics.java_rss_bytes' => 'sometimes|integer|min:0',
            'telemetry.metrics.cpu_host_percent' => 'sometimes|numeric|min:0|max:100',
        ]);

        $hash = hash('sha256', $token);
        $grants = [];
        $authenticated = DB::transaction(function () use ($data, $hash, &$grants) {
            $query = DB::table('omcp_connections')->where('node_id', $data['node_id']);
            $record = (clone $query)->lockForUpdate()->first();
            if (!$record || !$record->credential_hash || !hash_equals($record->credential_hash, $hash)) {
                return false;
            }
            $query->update([
                'last_seen_at' => now(),
                'telemetry' => !empty($data['capabilities']['native_enabled']) && isset($data['telemetry']) ? json_encode($data['telemetry'], JSON_THROW_ON_ERROR) : null,
                'capabilities' => json_encode($data['capabilities'] + array_intersect_key($data, ['runtime' => true]), JSON_THROW_ON_ERROR),
                'updated_at' => now(),
            ]);
            $console = app(\Pterodactyl\Services\Omcp\LiveConsole::class);
            $console->capture((int) $data['node_id'], $hash, $data);
            $grants = $console->grants((int) $data['node_id'], $data);
            return true;
        });
        abort_unless($authenticated, 401, 'Invalid connector credential.');
        return response()->json(['ok' => true, 'heartbeat_interval' => 5, 'stream_enabled' => strlen((string) config('omcp.console_push_secret')) >= 32] + (!empty($data['capabilities']['fleet_live_console']) ? ['live_grants' => (object) $grants] : []))->header('Cache-Control', 'no-store');
    }

    public function frames(Request $request): JsonResponse
    {
        $secret = (string) config('omcp.console_push_secret');
        $port = (int) config('omcp.console_relay_port');
        abort_unless(strlen($secret) >= 32 && $port >= 1024 && $port <= 65535, 503);
        $token = $this->token($request);
        $data = $request->validate([
            'node_id' => 'required|integer|min:1', 'frames' => 'required|array|min:1|max:32',
            'frames.*' => 'required|array:instance,grant,stream,start,end,gap,data',
            'frames.*.instance' => 'required|uuid|distinct', 'frames.*.grant' => 'required|uuid',
            'frames.*.stream' => ['required','regex:/\\A[a-f0-9]{32}\\z/'],
            'frames.*.start' => 'required|integer|min:0|max:9007199254740991',
            'frames.*.end' => 'required|integer|min:1|max:9007199254740991',
            'frames.*.gap' => 'required|boolean', 'frames.*.data' => 'required|string|max:4668',
        ]);
        $node = (int) $data['node_id'];
        $record = DB::table('omcp_connections')->where('node_id', $node)->first();
        abort_unless($record && hash_equals($record->credential_hash ?? '', hash('sha256', $token)), 401);
        abort_unless($record->last_seen_at && \Illuminate\Support\Carbon::parse($record->last_seen_at)->gt(now()->subSeconds(20)), 409);
        $caps = json_decode($record->capabilities ?? '{}', true);
        $grants = app(\Pterodactyl\Services\Omcp\LiveConsole::class)->grants($node, ['capabilities' => $caps, 'runtime' => $caps['runtime'] ?? null]);
        $frames = [];
        foreach ($data['frames'] as $frame) {
            if (($grants[$frame['instance']] ?? null) !== $frame['grant']) {
                continue;
            }
            $raw = base64_decode($frame['data'], true);
            abort_unless(is_string($raw) && strlen($raw) <= 3500 && strlen($raw) === $frame['end'] - $frame['start'], 422);
            $frames[] = $frame;
        }
        if ($frames) {
            $response = \Illuminate\Support\Facades\Http::withToken($secret)->timeout(2)
                ->withOptions(['allow_redirects' => false, 'proxy' => ''])
                ->post('http://127.0.0.1:' . $port . '/_omcp/frames', ['frames' => $frames, 'epoch' => hash('sha256', $record->credential_hash)]);
            abort_unless($response->status() === 204, 503, 'Console relay unavailable.');
        }
        return response()->json(['ok' => true])->header('Cache-Control', 'no-store');
    }

    private function token(Request $request): string
    {
        $token = $request->bearerToken();
        abort_unless(is_string($token) && preg_match('/\A[0-9a-f]{64}\z/D', $token), 401, 'Invalid credential.');
        return $token;
    }
}
