<?php

namespace Pterodactyl\Tests\Integration\Omcp;

use Illuminate\Support\Facades\DB;
use Pterodactyl\Services\Omcp\Marketplace;
use Symfony\Component\HttpKernel\Exception\HttpException;
use ZipArchive;

class MarketplaceTest extends OmcpIntegrationTestCase
{
    public function testSignedLinkLifecycleAndTamperRejection(): void
    {
        if (!class_exists(ZipArchive::class) || !function_exists('sodium_crypto_sign_keypair')) {
            $this->markTestSkipped('ZIP and Sodium are required.');
        }
        $key = sodium_crypto_sign_keypair();
        config(['omcp.marketplace_keys'=>json_encode(['studio'=>base64_encode(sodium_crypto_sign_publickey($key))])]);
        $payload = '{"links":[{"label":"My account","target":"account"}]}';
        $id = 'studio.account';
        $m = ['id'=>$id,'version'=>'1.0.0','api'=>1,'kind'=>'extension','name'=>'Accounts','description'=>'A local account link.',
            'permissions'=>['dashboard.links'],'requires'=>(object)[],'sha256'=>hash('sha256',$payload)];
        $manifest = json_encode($m,JSON_THROW_ON_ERROR);
        $file = tempnam(sys_get_temp_dir(),'omcp-package-');
        try {
            $zip = new ZipArchive();
            $this->assertTrue($zip->open($file,ZipArchive::CREATE | ZipArchive::OVERWRITE));
            $zip->addFromString('manifest.json',$manifest);
            $zip->addFromString('manifest.sig',base64_encode(sodium_crypto_sign_detached($manifest,sodium_crypto_sign_secretkey($key))));
            $zip->addFromString('payload.json',$payload);
            $zip->close();
            $market = app(Marketplace::class);
            $market->import($file,1);
            $market->import($file,1);
            $this->assertSame([], $market->dashboardLinks());
            $market->change($id,'enable','1.0.0',null,['dashboard.links'],1,0);
            $this->assertSame('/account',$market->dashboardLinks()[0]['url']);
            config(['omcp.marketplace_keys'=>'{}']);
            $this->assertSame([], $market->dashboardLinks());
            $market->change($id,'disable',null,'1.0.0',[],1,0);
            $market->change($id,'remove',null,null,[],1,0);
            $this->assertSame(4,DB::table('omcp_package_events')->where('package',$id)->count());
            config(['omcp.marketplace_keys'=>json_encode(['studio'=>base64_encode(sodium_crypto_sign_publickey($key))])]);
            $zip->open($file);
            $zip->addFromString('payload.json',str_replace('My account','Changed',$payload));
            $zip->close();
            $this->expectException(HttpException::class);
            $market->import($file,1);
        } finally {
            unlink($file);
        }
    }
}
