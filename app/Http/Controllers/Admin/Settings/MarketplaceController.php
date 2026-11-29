<?php

namespace Pterodactyl\Http\Controllers\Admin\Settings;

use Illuminate\Http\Request;
use Pterodactyl\Http\Controllers\Controller;
use Pterodactyl\Services\Omcp\Appearance;
use Pterodactyl\Services\Omcp\Marketplace;
use Pterodactyl\Services\Omcp\PackageVerifier;

class MarketplaceController extends Controller
{
    public function index(Request $request, Marketplace $market, Appearance $appearance)
    {
        $query = $request->validate(['q'=>'nullable|string|max:80','kind'=>'nullable|in:theme,extension']);
        $packages = array_filter($market->catalog(), static function ($p) use ($query) {
            $latest = reset($p['versions']);
            return (empty($query['kind']) || $query['kind'] === $p['kind']) &&
                str_contains(mb_strtolower($p['id'].' '.$latest['name'].' '.$latest['description']),mb_strtolower($query['q'] ?? ''));
        });
        return view('admin.settings.marketplace',['packages'=>$packages,'query'=>$query,'revision'=>$appearance->state()['revision']]);
    }

    public function import(Request $request, Marketplace $market)
    {
        $request->validate(['package'=>'required|file|max:128']);
        $market->import($request->file('package')->getRealPath(),(int) $request->user()->id);
        return redirect()->route('admin.settings.marketplace')->with('market_notice','Package imported.');
    }

    public function change(Request $request, string $id, Marketplace $market)
    {
        $data = $request->validate(['operation'=>'required|in:enable,disable,remove,rollback,apply',
            'version'=>['nullable','string','regex:'.PackageVerifier::VERSION],
            'expected'=>['present','nullable','string','regex:'.PackageVerifier::VERSION],
            'approved'=>'nullable|array|max:1', 'approved.*'=>'string|in:dashboard.links,appearance.theme',
            'theme_revision'=>'required_if:operation,apply|integer|min:1']);
        $market->change($id,$data['operation'],$data['version'] ?? null,$data['expected'],$data['approved'] ?? [],(int) $request->user()->id,(int) ($data['theme_revision'] ?? 0));
        return redirect()->route('admin.settings.marketplace')->with('market_notice','Package changes saved.');
    }
}
