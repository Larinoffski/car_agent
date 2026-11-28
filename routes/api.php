<?php

use App\Modules\Agent\Http\Controllers\ChatActionController;
use App\Modules\Agent\Http\Controllers\ChatController;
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

    // The chat has no accounts: the conversation id (a UUID) is its only credential (ADR 0057). The ids are not
    // constrained here: a path id that is not a UUID reaches the controller and is a 404 with the same body as an id
    // nobody has, and not the router's own 404.
    Route::post('chat', [ChatController::class, 'store'])->middleware('throttle:chat')->name('chat.store');
    Route::get('chat/{conversation_id}', [ChatController::class, 'show'])->middleware('throttle:chat-actions')->name('chat.show');
    Route::post('chat/{conversation_id}/actions/{action_id}/confirm', [ChatActionController::class, 'confirm'])->middleware('throttle:chat-actions')->name('chat.actions.confirm');
    Route::post('chat/{conversation_id}/actions/{action_id}/decline', [ChatActionController::class, 'decline'])->middleware('throttle:chat-actions')->name('chat.actions.decline');
});
