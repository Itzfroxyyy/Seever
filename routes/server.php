<?php

use DriftXAddons\Backups\Http\Controllers\BackupsController;
use DriftXAddons\Config\Http\Controllers\ConfigController;
use DriveBackups\Http\Controllers\HistoryController;
use DriveBackups\Http\Controllers\ScheduleController;
use DriveBackups\Http\Controllers\UploadController;
use DriftXAddons\Plugins\Http\Controllers\BrowseController;
use DriftXAddons\Plugins\Http\Controllers\InstallController;
use DriftXAddons\Plugins\Http\Controllers\ModsBrowseController;
use DriftXAddons\Plugins\Http\Controllers\ServerProfileController;
use Illuminate\Support\Facades\Route;

// All under /api/client/servers/{server}/extensions/drive-backups
Route::get('/overview', [UploadController::class, 'overview']);
Route::post('/uploads', [UploadController::class, 'store']);
Route::delete('/uploads/{upload}', [UploadController::class, 'destroy'])->whereNumber('upload');
Route::put('/schedule', [ScheduleController::class, 'update']);

// History (every backup ever made, including removed ones) and the activity log.
Route::get('/history', [HistoryController::class, 'history']);
Route::get('/logs', [HistoryController::class, 'logs']);
Route::delete('/logs', [HistoryController::class, 'clearLogs']);
Route::post('/sync', [HistoryController::class, 'sync']);

// Plugin installer add-on: /api/client/servers/{server}/extensions/driftx/addons/plugins/...
Route::prefix('addons/plugins')->name('addons.plugins.')->group(function () {
    Route::get('/availability', [BrowseController::class, 'availability'])->name('availability');
    Route::get('/platforms', [BrowseController::class, 'platforms'])->name('platforms');
    Route::get('/meta', [BrowseController::class, 'meta'])->name('meta');
    Route::get('/server', [ServerProfileController::class, 'plugins'])->name('server');
    Route::get('/search', [BrowseController::class, 'search'])->name('search');
    Route::get('/projects/{project}', [BrowseController::class, 'details'])->where('project', '[A-Za-z0-9_.~-]+')->name('details');
    Route::get('/projects/{project}/versions', [BrowseController::class, 'versions'])->where('project', '[A-Za-z0-9_.~-]+')->name('versions');
    Route::post('/install', [InstallController::class, 'install'])->name('install');
});

// Mods (same add-on and settings as Plugins): /api/client/servers/{server}/extensions/driftx/addons/mods/...
Route::prefix('addons/mods')->name('addons.mods.')->group(function () {
    Route::get('/platforms', [ModsBrowseController::class, 'platforms'])->name('platforms');
    Route::get('/meta', [ModsBrowseController::class, 'meta'])->name('meta');
    Route::get('/server', [ServerProfileController::class, 'mods'])->name('server');
    Route::get('/search', [ModsBrowseController::class, 'search'])->name('search');
    Route::get('/projects/{project}', [ModsBrowseController::class, 'details'])->where('project', '[A-Za-z0-9_.-]+')->name('details');
    Route::get('/projects/{project}/versions', [ModsBrowseController::class, 'versions'])->where('project', '[A-Za-z0-9_.-]+')->name('versions');
    Route::get('/versions/{version}', [ModsBrowseController::class, 'version'])->where('version', '[A-Za-z0-9_.-]+')->name('version');
    Route::post('/install', [InstallController::class, 'install'])->defaults('kind', 'mods')->name('install');
});

// Backups add-on: /api/client/servers/{server}/extensions/driftx/addons/backups/...
Route::prefix('addons/backups')->name('addons.backups.')->group(function () {
    Route::get('/overview', [BackupsController::class, 'overview'])->name('overview');
    Route::put('/schedule', [BackupsController::class, 'schedule'])->name('schedule');
    Route::post('/run', [BackupsController::class, 'run'])->name('run');
});

// Configuration add-on: /api/client/servers/{server}/extensions/driftx/addons/config/...
Route::get('/addons/config/profile', [ConfigController::class, 'profile'])->name('addons.config.profile');

// Resolve the current server's numeric admin ID only for root administrators.
Route::get('/admin-view', [\DriftXAddons\Config\Http\Controllers\ServerAdminViewController::class, 'show'])->name('admin-view');

Route::get('/bluemap/session', [\DriftXAddons\Config\Http\Controllers\BlueMapGatewayController::class, 'session']);
