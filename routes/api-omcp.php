<?php

use Illuminate\Support\Facades\Route;
use Pterodactyl\Http\Controllers\Api\Omcp\ConnectionController;

Route::post('/enroll', [ConnectionController::class, 'enroll'])->middleware('throttle:10,1');
Route::post('/console/frames', [ConnectionController::class, 'frames'])->middleware('throttle:100,1');
Route::post('/manifest', [ConnectionController::class, 'manifest'])->middleware('throttle:10,1');
Route::post('/heartbeat', [ConnectionController::class, 'heartbeat'])->middleware('throttle:120,1');

Route::post('/jobs/claim', [\Pterodactyl\Http\Controllers\Api\Omcp\JobController::class, 'claim'])->middleware('throttle:120,1');
Route::post('/jobs/renew', [\Pterodactyl\Http\Controllers\Api\Omcp\JobController::class, 'renew'])->middleware('throttle:120,1');
Route::post('/jobs/complete', [\Pterodactyl\Http\Controllers\Api\Omcp\JobController::class, 'complete'])->middleware('throttle:120,1');

Route::get('/transfers/{job}', [\Pterodactyl\Http\Controllers\Api\Omcp\TransferController::class, 'download'])->whereUuid('job')->middleware('throttle:30,1');
Route::post('/transfers/{job}', [\Pterodactyl\Http\Controllers\Api\Omcp\TransferController::class, 'upload'])->whereUuid('job')->middleware('throttle:30,1');
