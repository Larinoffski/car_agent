<?php

use App\Modules\Knowledge\Http\Controllers\KnowledgeSearchController;
use App\Modules\Listings\Http\Controllers\ListingController;
use App\Modules\Listings\Http\Controllers\ListingSearchController;
use Illuminate\Support\Facades\Route;

// The read API is public in the MVP (ADR 0037); Laravel adds the /api prefix.
Route::prefix('v1')->name('api.v1.')->group(function () {
    Route::get('listings', [ListingController::class, 'index'])->name('listings.index');
    Route::get('listings/search', ListingSearchController::class)->middleware('throttle:listing-search')->name('listings.search');
    Route::get('knowledge/search', KnowledgeSearchController::class)->middleware('throttle:knowledge-search')->name('knowledge.search');
    Route::get('listings/{id}', [ListingController::class, 'show'])->where('id', '[0-9]{1,18}')->name('listings.show');
});
