<?php

use App\Modules\Listings\Http\Controllers\ListingController;
use Illuminate\Support\Facades\Route;

// The read API is public in the MVP (ADR 0037); Laravel adds the /api prefix.
Route::prefix('v1')->name('api.v1.')->group(function () {
    Route::get('listings', [ListingController::class, 'index'])->name('listings.index');
    Route::get('listings/{id}', [ListingController::class, 'show'])->where('id', '[0-9]{1,18}')->name('listings.show');
});
