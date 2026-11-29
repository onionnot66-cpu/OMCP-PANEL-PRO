<?php

namespace Pterodactyl\Tests\Integration\Omcp;

use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Location;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Omcp\InstanceRegistry;
use Pterodactyl\Services\Omcp\SftpAccess;
use Symfony\Component\HttpKernel\Exception\HttpException;

class SftpAccessTest extends OmcpIntegrationTestCase
{
    private function denied(int $status, callable $action): void
    {
        try {
            $action();
            $this->fail('Unexpected SFTP authorization.');
        } catch (HttpException $e) {
            $this->assertSame($status, $e->getStatusCode());
        }
    }

    public function testPerInstanceOwnerAccessAndReleaseGuard(): void
    {
        $node = Node::factory()->create(['location_id' => Location::factory()->create()->id, 'memory' => 4096, 'disk' => 8192]);
        $owner = User::factory()->create();
        $other = User::factory()->create();
        DB::table('omcp_connections')->insert(['node_id' => $node->id, 'credential_hash' => hash('sha256', random_bytes(32)),
            'last_seen_at' => now(), 'capabilities' => json_encode(['fleet_enabled' => true, 'runtime' => 'docker']), 'created_at' => now(), 'updated_at' => now()]);
        $registry = app(InstanceRegistry::class);
        $id = $registry->reserve($node->id, ['owner_id' => $owner->id, 'name' => 'SFTP fixture', 'runtime' => 'docker',
            'software' => 'vanilla', 'version' => '1.21.4', 'port' => 25565, 'memory_mib' => 1024, 'disk_mib' => 4096]);
        $service = app(SftpAccess::class);
        $fingerprint = 'SHA256:' . str_repeat('a', 43);
        $this->denied(422, fn () => $service->register($node->id, $id, '127.0.0.1', 22242, $fingerprint));
        $service->register($node->id, $id, 'sftp.example.com', 22242, $fingerprint);
        $this->assertSame(SftpAccess::username($id), $service->ownerAccess($owner->id, [$id])[$id]->username);
        $this->assertSame([], $service->ownerAccess($other->id, [$id]));
        $this->denied(409, fn () => $service->register($node->id, $id, 'sftp.example.com', 22243, $fingerprint));
        $this->denied(409, fn () => $registry->release($node->id, $id));
        DB::table('omcp_instances')->where('id', $id)->update(['owner_id' => $other->id]);
        $this->assertSame([], $service->ownerAccess($owner->id, [$id]));
        $this->assertSame([], $service->ownerAccess($other->id, [$id]));
        $service->clear($node->id, $id);
        $registry->release($node->id, $id);
        $this->assertDatabaseMissing('omcp_instances', ['id' => $id]);
    }
}
