<?php

namespace Pterodactyl\Http\Controllers\Api\Client;

use Illuminate\Http\Request;
use Pterodactyl\Http\Controllers\Controller;
use Pterodactyl\Services\Omcp\Appearance;

class AppearanceController extends Controller
{
    public function update(Request $request, Appearance $appearance)
    {
        $appearance->setPreferences((int) $request->user()->id, $request->only(['mode','opacity','backgroundImage']));
        return response()->json(['saved'=>true])->header('Cache-Control','no-store');
    }
}
