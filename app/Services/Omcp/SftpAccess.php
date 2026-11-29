<?php

namespace Pterodactyl\Services\Omcp;

use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Node;

class SftpAccess
{
    public static function username(string $id): string
    {
        abort_unless(preg_match('/\A[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}\z/', $id), 422);
        return 'omcpsftp_' . substr(str_replace('-', '', $id), 0, 20);
    }

    public function register(int $node, string $id, string $host, int $port, string $fingerprint): void
    {
        // Only an existing, independently verified staging endpoint may be
        // registered. Never contact arbitrary hosts or store private SSH keys.
        $host = GameRoutes::endpoint($host);
        abort_unless($port >= 1024 && $port <= 65535 && preg_match('/\ASHA256:[A-Za-z0-9+\/]{43}\z/', $fingerprint), 422, 'Valid public endpoint and OpenSSH SHA256 host fingerprint required.');
        DB::transaction(function () use ($node, $id, $host, $port, $fingerprint) {
            Node::query()->lockForUpdate()->findOrFail($node);
            $row = DB::table('omcp_instances')->where('node_id', $node)->where('id', $id)->lockForUpdate()->first();
            abort_unless($row && $row->owner_id && !$row->retired_at && !$row->retirement_job_id, 404);
            abort_if(DB::table('omcp_sftp_access')->where('instance_id', $id)->exists(), 409, 'Revoke the previous SSH account externally and clear its registration first.');
            DB::table('omcp_sftp_access')->insert(['instance_id' => $id, 'owner_id' => $row->owner_id,
                'host' => $host, 'port' => $port, 'username' => self::username($id), 'fingerprint' => $fingerprint,
                'created_at' => now(), 'updated_at' => now()]);
        });
    }

    public function clear(int $node, string $id): void
    {
        DB::transaction(function () use ($node, $id) {
            Node::query()->lockForUpdate()->findOrFail($node);
            abort_unless(DB::table('omcp_instances')->where('node_id', $node)->where('id', $id)->lockForUpdate()->first(), 404);
            abort_if(DB::table('omcp_jobs')->where('node_id', $node)->whereIn('action', ['instance.world_sftp_import', 'instance.world_sftp_export'])
                ->whereIn('state', ['queued', 'running'])->where('expires_at', '>', now())->exists(), 409, 'Wait for active SFTP transfers to finish before clearing access.');
            DB::table('omcp_sftp_access')->where('instance_id', $id)->delete();
        });
    }

    public function ownerAccess(int $owner, array $ids): array
    {
        return DB::table('omcp_sftp_access as s')->join('omcp_instances as i', 'i.id', '=', 's.instance_id')
            ->where('s.owner_id', $owner)->where('i.owner_id', $owner)->whereNull('i.retired_at')->whereNull('i.retirement_job_id')
            ->whereIn('i.id', $ids)->select(['s.instance_id', 's.host', 's.port', 's.username', 's.fingerprint'])
            ->get()->keyBy('instance_id')->all();
    }
}
