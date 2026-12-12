<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Dashboard\DashboardController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| The dashboard
|--------------------------------------------------------------------------
|
| Read-only. The summary decides card by card what this person may see, so
| it needs no permission of its own beyond belonging to the account; the
| strip of locations needs sight of the properties or their bookings. The
| weather is fetched by the server from Open-Meteo and cached: no browser
| ever calls it, and no key is involved.
|
*/

Route::prefix('dashboard')->name('dashboard.')->group(function (): void {
    Route::get('summary', [DashboardController::class, 'summary'])
        ->middleware('throttle:120,1')->name('summary');

    Route::get('locations', [DashboardController::class, 'locations'])
        ->middleware(['permission:properties.view,reservations.view,calendar.view', 'throttle:60,1'])->name('locations');
});
