<?php

use App\Http\Controllers\Api\FileController;
use App\Http\Controllers\Api\OfficeController;
use App\Http\Controllers\Api\PublicController;
use App\Http\Controllers\Api\SessionController;
use App\Http\Controllers\Api\SyncController;
use Illuminate\Support\Facades\Route;

// ---------------------------------------------------------------- the door
// Every limit has a name of its own, or all of them would count together. Guests on the Wi-Fi of the shop share one address, so the limits are wide; a table has its own in the controller.
Route::get('door', [SessionController::class, 'door']);
Route::post('join', [SessionController::class, 'join'])->middleware('throttle:10,10,join');
Route::post('pin', [SessionController::class, 'pin'])->middleware('throttle:20,1,pin');
Route::post('enter', [SessionController::class, 'enter'])->middleware('throttle:20,1,enter');

// ---------------------------------------------------------------- guests, with a link or a QR code
Route::controller(PublicController::class)->prefix('public')->group(function (): void {
    Route::get('shop/{slug}', 'shop')->middleware('throttle:240,1,menu');
    Route::get('table/{token}', 'table')->where('token', '[A-Za-z0-9]{28}')->middleware('throttle:240,1,menu');
    Route::post('order', 'order')->middleware('throttle:30,1,order');
    Route::post('call', 'call')->middleware('throttle:30,1,call');
    Route::get('track/{token}', 'track')->where('token', '[A-Za-z0-9]{24}')->middleware('throttle:600,1,track');
    Route::get('bill/{token}', 'bill')->where('token', '[A-Za-z0-9]{24}')->middleware('throttle:120,1,bill');
    Route::post('feedback/{token}', 'feedback')->where('token', '[A-Za-z0-9]{24}')->middleware('throttle:20,1,feedback');
    Route::get('tv/{token}', 'tv')->where('token', '[A-Za-z0-9]{24}')->middleware('throttle:240,1,tv');
    Route::get('photo/{shop}/{uuid}', 'photo')->whereUuid(['shop', 'uuid'])->middleware('throttle:3000,1,photo');
});

// ---------------------------------------------------------------- the restaurant
Route::middleware('signed-in')->group(function (): void {
    Route::post('session/device', [SessionController::class, 'device'])->name('session.device');
    Route::post('session/leave', [SessionController::class, 'leave'])->name('session.leave');

    Route::controller(SyncController::class)->group(function (): void {
        Route::post('acts', 'acts');
        Route::get('feed', 'feed');
        Route::get('pulse', 'pulse');
        Route::get('find', 'find');
        Route::get('days', 'days');
        Route::get('party/{uuid}', 'party')->whereUuid('uuid');
        Route::get('records/{kind}', 'records');
        Route::get('report/{name}', 'report');
        Route::get('work/{name}', 'work');
        // It only reads, but the list of dishes is too long for an address.
        Route::post('plan', 'plan')->name('session.plan');
        Route::get('starter/{type}', 'starter');
    });
    Route::controller(FileController::class)->group(function (): void {
        Route::post('files', 'store');
        Route::get('files/{uuid}', 'show')->whereUuid('uuid');
        Route::post('logo', 'logo');
    });
    Route::controller(OfficeController::class)->middleware('role:owner')->group(function (): void {
        Route::get('devices', 'devices');
        Route::post('devices', 'invite');
        // An owner whose package is full or has ended can still take a lost phone out, and leave.
        Route::post('devices/{id}/drop', 'drop')->whereNumber('id')->name('session.drop');
        Route::post('delete', 'delete')->name('session.delete');
        Route::get('audits', 'audits');
        Route::get('usage', 'usage');
        Route::post('slug', 'slug');
        Route::post('referral', 'referral')->middleware('throttle:10,10,referral');
    });
});
