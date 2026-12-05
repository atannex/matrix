<?php

use Atannex\Matrix\Http\Controllers\BeaconController;
use Atannex\Matrix\Http\Controllers\EngagementController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Matrix API
|--------------------------------------------------------------------------
|
| {token} is the item's signed tracking token (Matrix::token($item), or
| $item->matrixToken()), so only items the site rendered can be engaged with.
| {comment} ids stop at 18 digits, short of overflowing a PHP int.
|
| Prefix, name and middleware come from config('matrix.routes'); with
| "enabled" off, no route is registered and you may define your own.
|
*/

if (! config('matrix.routes.enabled', true)) {
    return;
}

Route::prefix((string) config('matrix.routes.prefix', 'matrix'))
    ->name((string) config('matrix.routes.name', 'matrix.'))
    ->middleware((array) config('matrix.routes.middleware', ['web']))
    ->group(function () {
        Route::post('beacon/view', [BeaconController::class, 'view'])->name('beacon.view');
        Route::post('beacon/read', [BeaconController::class, 'read'])->name('beacon.read');
        Route::post('beacon/click', [BeaconController::class, 'click'])->name('beacon.click');

        Route::post('batch', [EngagementController::class, 'batch'])->name('batch');

        Route::controller(EngagementController::class)->prefix('{token}')->where(['token' => '[A-Za-z0-9_\-]+\.[A-Za-z0-9_\-]+'])->group(function () {
            Route::get('/', 'show')->name('show');

            Route::post('reactions', 'react')->name('react');
            Route::delete('reactions', 'unreact')->name('unreact');

            Route::post('ratings', 'rate')->name('rate');
            Route::delete('ratings', 'unrate')->name('unrate');

            Route::get('reviews', 'reviews')->name('reviews');
            Route::post('reviews', 'review')->name('review');
            Route::delete('reviews', 'unreview')->name('unreview');

            Route::get('comments', 'comments')->name('comments');
            Route::post('comments', 'comment')->name('comment');
            Route::patch('comments/{comment}', 'editComment')->where('comment', '[0-9]{1,18}')->name('comments.edit');
            Route::delete('comments/{comment}', 'deleteComment')->where('comment', '[0-9]{1,18}')->name('comments.delete');
            Route::post('comments/{comment}/like', 'likeComment')->where('comment', '[0-9]{1,18}')->name('comments.like');

            Route::post('shares', 'share')->name('share');

            Route::post('bookmark', 'bookmark')->name('bookmark');
            Route::delete('bookmark', 'unbookmark')->name('unbookmark');

            Route::post('follow', 'follow')->name('follow');
            Route::delete('follow', 'unfollow')->name('unfollow');

            Route::post('reports', 'report')->name('report');
        });
    });
