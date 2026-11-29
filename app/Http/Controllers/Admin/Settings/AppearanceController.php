<?php

namespace Pterodactyl\Http\Controllers\Admin\Settings;

use Illuminate\Http\Request;
use Pterodactyl\Http\Controllers\Controller;
use Pterodactyl\Services\Omcp\Appearance;

class AppearanceController extends Controller
{
    public function index(Appearance $appearance)
    {
        return view('admin.settings.appearance', $appearance->state());
    }

    public function update(Request $request, Appearance $appearance)
    {
        $data = $request->validate(['revision'=>'required|integer|min:1','operation'=>'required|in:save,reset,rollback','theme'=>'required_if:operation,save|array']);
        $appearance->save((int) $data['revision'], $data['operation'], $data['theme'] ?? []);
        return response()->json($appearance->state())->header('Cache-Control','no-store');
    }
}
