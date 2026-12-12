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
            Route::middleware(['throttle:120,1'])
                ->get('/ac-content/{uuid}/{token}/{path}', CmDownloadController::class)
                ->where(['uuid' => '[0-9a-fA-F-]{36}', 'token' => '[a-f0-9]{64}', 'path' => '.+\.(zip|7z|rar)'])
                ->name('ac-manager.cm-download');
        });
    }
}
