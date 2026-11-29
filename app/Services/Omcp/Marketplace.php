<?php

namespace Pterodactyl\Services\Omcp;

use Illuminate\Support\Facades\DB;

class Marketplace
{
    public function __construct(private PackageVerifier $verifier, private Appearance $appearance) {}

    private function lock(): void
    {
        abort_unless(DB::table('omcp_marketplace_lock')->where('id',1)->lockForUpdate()->first(), 503);
    }

    private function event(int $actor, string $operation, string $id, ?string $version): void
    {
        DB::table('omcp_package_events')->insert(['actor_id'=>$actor,'operation'=>$operation,'package'=>$id,'version'=>$version,'created_at'=>now()]);
    }

    public function import(string $file, int $actor): void
    {
        $data = $this->verifier->inspect($file);
        $m = $data['manifest'];
        DB::transaction(function () use ($data, $m, $actor) {
            $this->lock();
            $id = $m['id'];
            $package = DB::table('omcp_packages')->where('package',$id)->first();
            if (!$package) {
                abort_if(DB::table('omcp_packages')->count() >= 128, 409, 'Package capacity reached.');
                DB::table('omcp_packages')->insert(['package'=>$id,'kind'=>$m['kind']]);
            } else {
                abort_if($package->kind !== $m['kind'], 409, 'Package type cannot change.');
            }
            $versions = DB::table('omcp_package_versions')->where('package',$id);
            $existing = (clone $versions)->where('version',$m['version'])->first();
            if ($existing) {
                abort_unless(hash_equals($existing->digest,$data['digest']) && hash_equals($existing->fingerprint,$data['fingerprint']), 409, 'Published versions are immutable.');
                return;
            }
            abort_if($versions->count() >= 24, 409, 'Version capacity reached.');
            DB::table('omcp_package_versions')->insert(['package'=>$id,'version'=>$m['version'],
                'manifest'=>json_encode($m, JSON_THROW_ON_ERROR), 'payload'=>json_encode($data['payload'], JSON_THROW_ON_ERROR),
                'digest'=>$data['digest'],'fingerprint'=>$data['fingerprint']]);
            $this->event($actor,'import',$id,$m['version']);
        });
    }

    public function catalog(): array
    {
        $items = [];
        $rows = DB::table('omcp_packages as p')->join('omcp_package_versions as v','v.package','=','p.package')
            ->select('p.*','v.version','v.manifest','v.fingerprint')->orderBy('p.package')->get();
        foreach ($rows as $row) {
            $id = $row->package;
            $items[$id] ??= ['id'=>$id,'kind'=>$row->kind,'active'=>$row->active,'previous'=>$row->previous,'versions'=>[]];
            $m = json_decode($row->manifest,true,16,JSON_THROW_ON_ERROR);
            $items[$id]['versions'][$row->version] = $m + ['trusted'=>$this->verifier->trusted($id,$row->fingerprint)];
        }
        foreach ($items as &$item) {
            uksort($item['versions'], static fn ($a,$b) => version_compare($b,$a));
        }
        return $items;
    }

    private function active(): array
    {
        $rows = DB::table('omcp_packages as p')->join('omcp_package_versions as v', function ($join) {
            $join->on('p.package','=','v.package')->on('p.active','=','v.version');
        })->select('v.*')->get();
        $graph = [];
        foreach ($rows as $row) { $graph[$row->package] = $row; }
        return $graph;
    }

    private function available(string $id, array &$graph, array &$memo, array $ancestors = []): bool
    {
        if (isset($memo[$id])) { return $memo[$id]; }
        $row = $graph[$id] ?? null;
        if (!$row || isset($ancestors[$id]) || !$this->verifier->trusted($id,$row->fingerprint)) { return false; }
        $ancestors[$id] = true;
        $m = json_decode($row->manifest,true,16,JSON_THROW_ON_ERROR);
        foreach ($m['requires'] as $dep=>$version) {
            if (($graph[$dep]->version ?? null) !== $version || !$this->available($dep,$graph,$memo,$ancestors)) { return $memo[$id] = false; }
        }
        return $memo[$id] = true;
    }

    public function change(string $id, string $operation, ?string $version, ?string $expected, array $approved, int $actor, int $themeRevision): void
    {
        DB::transaction(function () use ($id,$operation,$version,$expected,$approved,$actor,$themeRevision) {
            $this->lock();
            $package = DB::table('omcp_packages')->where('package',$id)->first();
            abort_unless($package,404);
            abort_unless($package->active === $expected,409,'The active version changed. Reload this page.');
            $graph = $this->active();
            if ($operation === 'remove') {
                abort_if($package->active !== null,409,'Disable the package before removing it.');
                DB::table('omcp_packages')->where('package',$id)->delete();
                $this->event($actor,'remove',$id,null);
                return;
            }
            if ($operation === 'apply') {
                $memo = [];
                abort_unless($package->kind === 'theme' && $this->available($id,$graph,$memo),409,'Enable a trusted theme first.');
                $this->appearance->save($themeRevision,'save',json_decode($graph[$id]->payload,true,16,JSON_THROW_ON_ERROR));
                $this->event($actor,'apply',$id,$package->active);
                return;
            }
            $target = match ($operation) {
                'enable' => $version ?? abort(422,'Select a version.'),
                'rollback' => $package->previous ?? abort(409,'No previous version.'),
                'disable' => null,
                default => abort(422),
            };
            if ($target === $package->active) { return; }
            foreach ($graph as $dependent) {
                $needs = json_decode($dependent->manifest,true,16,JSON_THROW_ON_ERROR)['requires'];
                abort_if(isset($needs[$id]) && $needs[$id] !== $target,409,'Disable dependent package '.$dependent->package.' first.');
            }
            if ($target !== null) {
                $row = DB::table('omcp_package_versions')->where(['package'=>$id,'version'=>$target])->first();
                abort_unless($row,404);
                $m = json_decode($row->manifest,true,16,JSON_THROW_ON_ERROR);
                abort_unless($approved === $m['permissions'],422,'Explicit permission approval is required.');
                $graph[$id] = $row;
                $memo = [];
                abort_unless($this->available($id,$graph,$memo),409,'Check publisher trust, dependency versions and dependency cycles.');
            }
            DB::table('omcp_packages')->where('package',$id)->update(['active'=>$target,'previous'=>$package->active]);
            $this->event($actor,$operation,$id,$target);
        });
    }

    public function dashboardLinks(): array
    {
        $graph = $this->active();
        $memo = [];
        $links = [];
        ksort($graph);
        foreach ($graph as $id=>$row) {
            $m = json_decode($row->manifest,true,16,JSON_THROW_ON_ERROR);
            if ($m['kind'] !== 'extension' || !$this->available($id,$graph,$memo)) { continue; }
            foreach (json_decode($row->payload,true,16,JSON_THROW_ON_ERROR)['links'] as $link) {
                $links[] = ['publisher'=>explode('.',$id,2)[0],'label'=>$link['label'],'url'=>PackageVerifier::LINKS[$link['target']]];
            }
        }
        return $links;
    }
}
