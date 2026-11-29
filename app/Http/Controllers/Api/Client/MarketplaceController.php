<?php

namespace Pterodactyl\Http\Controllers\Api\Client;

use Pterodactyl\Http\Controllers\Controller;
use Pterodactyl\Services\Omcp\Marketplace;

class MarketplaceController extends Controller
{
    public function links(Marketplace $market)
    {
        return response()->json(['links'=>$market->dashboardLinks()])->header('Cache-Control','private, no-store');
    }
}
