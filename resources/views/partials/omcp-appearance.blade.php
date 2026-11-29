@php
    $appearanceService = app(\Pterodactyl\Services\Omcp\Appearance::class);
    $appearanceState = $appearanceService->state();
    $preferences = auth()->check() ? $appearanceService->preferences((int) auth()->id()) : [];
@endphp
<link rel="stylesheet" href="{{ asset('css/omcp-appearance.css') }}">
<script id="omcp-appearance-data" type="application/json">{!! json_encode(['theme'=>$appearanceState['theme'],'preferences'=>(object)$preferences], JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT|JSON_THROW_ON_ERROR) !!}</script>
<script src="{{ asset('js/omcp-appearance.js') }}"></script>
