<?php

use AcManager\Http\AcController;
use Illuminate\Support\Facades\Route;

Route::prefix('{uuid}')->where(['uuid' => '[0-9a-fA-F-]{36}'])->group(function () {
    Route::get('catalog', [AcController::class, 'catalog']);
    Route::get('file', [AcController::class, 'file']);
    Route::get('config', [AcController::class, 'configShow']);
    Route::post('config', [AcController::class, 'configSave']);
    Route::delete('mods', [AcController::class, 'modDelete']);
    Route::post('upload/chunk', [AcController::class, 'uploadChunk']);
    Route::post('upload/finish', [AcController::class, 'uploadFinish']);
    Route::post('upload/folder/start', [AcController::class, 'folderStart']);
    Route::post('upload/folder/file', [AcController::class, 'folderFile']);
    Route::post('upload/folder/finish', [AcController::class, 'folderFinish']);
    Route::get('jobs/{job}', [AcController::class, 'jobShow']);
    Route::post('jobs/{job}/install', [AcController::class, 'jobInstall']);
    Route::delete('jobs/{job}', [AcController::class, 'jobCancel']);
    Route::post('restart', [AcController::class, 'restart']);
    Route::post('cache/toggle', [AcController::class, 'cacheToggle']);
    Route::post('cache/sync', [AcController::class, 'cacheSync']);
    Route::delete('cache', [AcController::class, 'cacheClear']);
});
