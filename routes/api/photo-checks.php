<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Operations\PhotoCheckController;
use App\Http\Controllers\Api\V1\Operations\PhotoCheckDeviceController;
use App\Http\Controllers\Api\V1\Operations\PhotoStandardController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Photo checks
|--------------------------------------------------------------------------
|
| What each apartment should look like, the live photos the supervisor app
| takes against it, and the damage they show.
|
| `inspections.perform` runs checks. `inspections.manage` also decides: turning
| a check on or off, approving by hand, waving a finding through. Every
| controller checks the property against the person's restricted list.
|
*/

Route::prefix('photo-checks')->name('photo-checks.')->middleware('permission:inspections.perform,inspections.manage')->group(function (): void {
    $manage = 'permission:inspections.manage';

    Route::get('places', [PhotoStandardController::class, 'places'])->name('places');

    Route::put('device', [PhotoCheckDeviceController::class, 'update'])->middleware('throttle:30,1')->name('device');

    Route::post('standards', [PhotoStandardController::class, 'store'])->name('standards.store');
    Route::get('standards/{standard}', [PhotoStandardController::class, 'show'])->name('standards.show');
    Route::patch('standards/{standard}', [PhotoStandardController::class, 'update'])->middleware($manage)->name('standards.update');
    Route::post('standards/{standard}/angles', [PhotoStandardController::class, 'addAngle'])->name('angles.store');
    Route::patch('angles/{angle}', [PhotoStandardController::class, 'updateAngle'])->name('angles.update');
    Route::delete('angles/{angle}', [PhotoStandardController::class, 'removeAngle'])->middleware($manage)->name('angles.destroy');
    Route::post('angles/{angle}/reference', [PhotoStandardController::class, 'reference'])->middleware('throttle:60,1')->name('angles.reference');

    Route::get('checks', [PhotoCheckController::class, 'index'])->name('checks.index');
    Route::post('checks', [PhotoCheckController::class, 'start'])->middleware('throttle:30,1')->name('checks.start');
    Route::get('checks/{check}', [PhotoCheckController::class, 'show'])->name('checks.show');
    Route::post('checks/{check}/approve', [PhotoCheckController::class, 'approve'])->middleware($manage)->name('checks.approve');
    Route::post('checks/{check}/angles/{angle}/shots', [PhotoCheckController::class, 'requestShot'])->middleware('throttle:60,1')->name('shots.request');
    Route::post('shots/{shot}/photo', [PhotoCheckController::class, 'photo'])->middleware('throttle:60,1')->name('shots.photo');
    Route::post('shots/{shot}/recheck', [PhotoCheckController::class, 'recheck'])->middleware('throttle:20,1')->name('shots.recheck');

    Route::get('damage', [PhotoCheckController::class, 'damage'])->name('damage');
    Route::patch('findings/{finding}', [PhotoCheckController::class, 'decide'])->middleware($manage)->name('findings.decide');
    Route::post('findings/{finding}/ticket', [PhotoCheckController::class, 'ticket'])->middleware([$manage, 'permission:tasks.create'])->name('findings.ticket');
    Route::post('findings/{finding}/claim', [PhotoCheckController::class, 'claim'])->middleware([$manage, 'permission:reservations.update'])->name('findings.claim');
});
