<?php

namespace AcManager\Providers;

use AcManager\Http\CmDownloadController;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider;
use Illuminate\Support\Facades\Route;

class AcManagerRoutesProvider extends RouteServiceProvider
{
    public function boot(): void
    {
        $this->routes(function () {
            Route::middleware(['web', 'auth'])
                ->prefix('/ac-manager')
                ->group(plugin_path('assetto-corsa-manager', 'routes/web.php'));

            // Content Manager downloads for players: no session or login, a secret token per server instead.
            // Each item is zipped on the fly from the bucket (see CmDownloadController).
            Route::middleware(['throttle:120,1'])
                ->prefix('/ac-content/{uuid}/{token}')
                ->where(['uuid' => '[0-9a-fA-F-]{36}', 'token' => '[a-f0-9]{64}', 'file' => '[^/]+\.(zip|7z|rar)'])
                ->group(function () {
                    Route::get('skins/{car}/{file}', [CmDownloadController::class, 'skin'])->name('ac-manager.cm-download.skin');
                    Route::get('{kind}/{file}', [CmDownloadController::class, 'item'])->where('kind', 'cars|tracks|weather')->name('ac-manager.cm-download');
                });
        });
    }
}
