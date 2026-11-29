<?php

namespace Pterodactyl\Tests\Integration\Omcp;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Pterodactyl\Models\Location;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Omcp\GameRoutes;
use Pterodactyl\Services\Omcp\InstanceRegistry;
use Symfony\Component\HttpKernel\Exception\HttpException;

class GameRoutesTest extends OmcpIntegrationTestCase
{
    private function denied(int $status, callable $fn): void
    {
        try {
            $fn();
            $this->fail('Unsafe network operation accepted.');
        } catch (HttpException $e) {
            $this->assertSame($status, $e->getStatusCode());
        }
    }

    public function testManagedDnsAndEndpointLifecycle(): void
    {
        $node = Node::factory()->create(['location_id' => Location::factory()->create()->id, 'memory' => 2048, 'disk' => 8192]);
        $owner = User::factory()->create();
        DB::table('omcp_connections')->insert(['node_id' => $node->id, 'credential_hash' => hash('sha256', random_bytes(32)),
            'last_seen_at' => now(), 'capabilities' => json_encode(['fleet_enabled' => true, 'runtime' => 'docker']), 'created_at' => now(), 'updated_at' => now()]);
        $registry = app(InstanceRegistry::class);
        $id = $registry->reserve($node->id, ['owner_id' => $owner->id, 'name' => 'Networking fixture', 'runtime' => 'docker',
            'software' => 'vanilla', 'version' => '1.21.4', 'memory_mib' => 1024, 'disk_mib' => 4096, 'port' => 25565]);
        $service = app(GameRoutes::class);
        $this->denied(422, fn () => $service->register($node->id, $id, 'direct', '127.0.0.1', 25565));
        $this->denied(422, fn () => GameRoutes::endpoint('https://example.com'));
        $this->assertSame('AAAA', GameRoutes::plan($id, '2606:4700:4700::1111', 'example.com')['type']);
        $service->register($node->id, $id, 'playit', 'endpoint.example.com', 25570);
        $this->denied(409, fn () => $registry->release($node->id, $id));

        $zone = str_repeat('a', 32);
        config(['omcp.dns.zone' => $zone, 'omcp.dns.domain' => 'example.com', 'omcp.dns.token' => 'fixture-token']);
        $plan = GameRoutes::plan($id, 'endpoint.example.com', 'example.com');
        $this->assertSame('CNAME', $plan['type']);
        $this->assertFalse($plan['proxied']);
        $this->assertSame('mc-' . str_replace('-', '', $id) . '.example.com', $plan['name']);
        $srv = GameRoutes::srvPlan($plan, 25570);
        $this->assertSame('_minecraft._tcp.' . $plan['name'], $srv['name']);
        $this->assertSame(['priority' => 0, 'weight' => 0, 'port' => 25570, 'target' => 'endpoint.example.com'], $srv['data']);
        $records = [$plan['name'] => array_replace($plan, ['id' => str_repeat('b', 32), 'comment' => 'unrelated'])];
        $writes = 0;
        Http::preventStrayRequests();
        Http::fake(['https://api.cloudflare.com/client/v4/zones/*' => function ($request) use (&$records, &$writes, $zone, $plan, $srv) {
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer fixture-token'));
            $this->assertStringContainsString('/zones/' . $zone . '/dns_records', $request->url());
            if ($request->method() === 'GET') {
                parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);
                // PHP normalizes dots in query parameter names.
                $name = $query['name_exact'] ?? '';
                $found = isset($records[$name]) ? [$records[$name]] : [];
                return Http::response(['success' => true, 'result' => $found, 'result_info' => ['total_count' => count($found)]]);
            }
            ++$writes;
            if ($request->method() === 'POST') {
                $body = $request->data();
                $expected = $body['type'] === 'SRV' ? $srv : $plan;
                $this->assertSame($expected, $body);
                $records[$body['name']] = $body + ['id' => str_repeat($body['type'] === 'SRV' ? 'c' : 'b', 32)];
                return Http::response(['success' => true, 'result' => $records[$body['name']]]);
            }
            $this->assertSame('DELETE', $request->method());
            $recordId = basename($request->url());
            foreach ($records as $name => $record) {
                if ($record['id'] === $recordId) {
                    unset($records[$name]);
                }
            }
            return Http::response(['success' => true, 'result' => ['id' => $recordId]]);
        }]);

        $this->denied(409, fn () => $service->publish($node->id, $id));
        $this->assertSame(0, $writes);
        $this->assertDatabaseHas('omcp_game_routes', ['instance_id' => $id, 'dns_state' => 'pending']);
        $this->denied(409, fn () => $service->register($node->id, $id, 'direct', '8.8.8.8', 25565));
        $this->denied(409, fn () => $service->clear($node->id, $id));
        $records = [$srv['name'] => array_replace($srv, ['id' => str_repeat('c', 32), 'comment' => 'unrelated'])];
        $this->denied(409, fn () => $service->publish($node->id, $id));
        $this->assertSame(0, $writes);
        $records = []; // Operator resolves unrelated records before retry.
        $service->publish($node->id, $id);
        $service->publish($node->id, $id);
        $this->assertSame(2, $writes);
        $this->assertDatabaseHas('omcp_game_routes', ['instance_id' => $id, 'dns_state' => 'published', 'hostname' => $plan['name'], 'srv_published' => true]);
        $service->unpublish($node->id, $id);
        $this->assertSame(4, $writes);
        $this->assertDatabaseHas('omcp_game_routes', ['instance_id' => $id, 'dns_state' => 'none', 'srv_published' => false]);
        $service->clear($node->id, $id);
        $registry->release($node->id, $id);
        $this->assertDatabaseMissing('omcp_instances', ['id' => $id]);
    }
}
