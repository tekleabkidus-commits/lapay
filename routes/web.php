<?php

declare(strict_types=1);

use App\Http\Site\Apps;
use App\Http\Site\DemoSite;
use App\Http\Site\Pages;
use Illuminate\Support\Facades\Route;

foreach (array_keys(Pages::ALL) as $path) {
    Route::get('/'.$path, [Pages::class, 'show']);
}
Route::post('contact', [Pages::class, 'contact'])->middleware('rate:contact,5,3600');

$slug = '[a-z0-9][a-z0-9-]{1,40}';
Route::controller(Apps::class)->group(static function () use ($slug): void {
    Route::get('brand/{ref}', 'picture')->where('ref', '[A-Za-z0-9_-]{4,60}');
    Route::get('agents/{slug}/app.webmanifest', 'manifest')->where('slug', $slug);
    Route::get('agents/{slug}/{page?}', 'agent')->where(['slug' => $slug, 'page' => '.*']);
    Route::get('office/{slug}/{page?}', 'office')->where(['slug' => $slug, 'page' => '.*']);
    Route::get('checkout/{slug}', 'checkout')->where('slug', $slug);
    Route::get('admin/{page?}', 'admin')->where('page', '.*');
    Route::get('developers/{page?}', 'developers')->where('page', '.*');
});

Route::controller(DemoSite::class)->prefix('demo')->middleware(DemoSite::class)->group(static function () use ($slug): void {
    Route::get('/', 'door');
    Route::post('/', 'open')->middleware('rate:demo,10');
    Route::get('bet/{slug}', 'site')->where('slug', $slug);
    Route::post('bet/{slug}', 'pay')->where('slug', $slug)->middleware('rate:demo-pay,60');
    Route::post('bet/{slug}/player', 'player')->where('slug', $slug);
});
