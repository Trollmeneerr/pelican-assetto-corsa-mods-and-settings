<?php

namespace AcManager\Providers;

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
        });
    }
}
