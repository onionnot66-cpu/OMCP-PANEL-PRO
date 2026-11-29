<?php

namespace Pterodactyl\Console\Commands\Omcp;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Pterodactyl\Models\Location;
use Pterodactyl\Models\Node;
use Pterodactyl\Services\Nodes\NodeCreationService;
use Pterodactyl\Services\Omcp\EnrollmentService;

class BootstrapNodeCommand extends Command
{
    protected $signature = 'omcp:node:bootstrap {--memory= : Explicit node RAM budget in MiB} {--disk= : Explicit disk budget in MiB} {--name=OMCP Local : Local node name} {--json : Emit only a machine-readable enrollment receipt}';
    protected $description = 'Create a dedicated local OMCP node and single-use connector enrollment token';

    public function handle(NodeCreationService $nodes, EnrollmentService $enrollment): int
    {
        $data = Validator::make(['memory' => $this->option('memory'), 'disk' => $this->option('disk'), 'name' => $this->option('name')], [
            'memory' => 'required|integer|min:128|max:1048576',
            'disk' => 'required|integer|min:512|max:1073741824',
            'name' => ['required', 'string', 'max:100', 'regex:/\A[\w .-]+\z/'],
        ])->validate();

        [$node, $token] = DB::transaction(function () use ($data, $nodes, $enrollment) {
            $location = Location::firstOrCreate(['short' => 'omcp-local'], ['long' => 'OMCP local host']);
            $location = Location::query()->lockForUpdate()->findOrFail($location->id);
            if (Node::query()->where('fqdn', '127.0.0.1')->exists() || Node::query()->where('name', $data['name'])->exists()) {
                throw new \RuntimeException('A local node or matching node name already exists. No credentials were rotated.');
            }
            $node = $nodes->handle([
                'name' => $data['name'], 'location_id' => $location->id,
                'fqdn' => '127.0.0.1', 'scheme' => 'http', 'public' => false,
                'description' => 'Dedicated outbound OMCP Connect node; no Wings endpoint.',
                'memory' => (int) $data['memory'], 'disk' => (int) $data['disk'],
                'memory_overallocate' => 0, 'disk_overallocate' => 0,
                'daemonBase' => '/var/lib/omcp', 'daemonListen' => 8080, 'daemonSFTP' => 2022, 'upload_size' => 64,
            ]);
            $token = $enrollment->issue($node->id);
            if ($token === null) {
                throw new \RuntimeException('Enrollment could not be issued.');
            }
            return [$node, $token];
        });

        if ($this->option('json')) {
            $this->line(json_encode(['node_id' => $node->id, 'token' => $token], JSON_THROW_ON_ERROR));
            return self::SUCCESS;
        }
        $this->info('Dedicated local OMCP node ID: ' . $node->id);
        $this->warn('Private enrollment token, expires in 15 minutes. Do not share or log.');
        $this->line($token);
        return self::SUCCESS;
    }
}
