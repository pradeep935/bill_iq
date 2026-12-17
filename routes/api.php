<?php

use App\Http\Controllers\TallyIntegrationController;
use App\Http\Controllers\HsnSacController;
use App\Http\Controllers\WebsiteSignupController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\PurchaseImportController;

Route::post('/purchase-credits/webhook', [PurchaseImportController::class, 'webhook'])->middleware('throttle:90,1');

Route::middleware('auth:sanctum')->get('/user', function ($request) {
    return $request->user();
});
Route::middleware('auth:sanctum')->get('/hsn-sac/search', [HsnSacController::class, 'search']);
Route::post('/tally/connector/ingest', [TallyIntegrationController::class, 'connectorIngest'])->middleware('throttle:60,1')->name('tally.connector.ingest');
Route::post('/tally/connector/pair', [TallyIntegrationController::class, 'connectorPair'])->middleware('throttle:10,1')->name('tally.connector.pair');
Route::post('/website/signup', [WebsiteSignupController::class, 'store'])->middleware('throttle:10,1')->name('website.signup');
Route::get('/website/plans', [WebsiteSignupController::class, 'plans'])->middleware('throttle:60,1')->name('website.plans');
