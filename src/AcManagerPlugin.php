<?php

namespace AcManager;

use AcManager\Filament\Server\Pages\AcModsPage;
use AcManager\Filament\Server\Pages\AcOverviewPage;
use AcManager\Filament\Server\Pages\AcSetupPage;
use Filament\Contracts\Plugin;
use Filament\Panel;

class AcManagerPlugin implements Plugin
{
    public function getId(): string
    {
        return 'assetto-corsa-manager';
    }

    public function register(Panel $panel): void
    {
        $id = str($panel->getId())->title();

        $panel->discoverPages(
            plugin_path($this->getId(), "src/Filament/$id/Pages"),
            "AcManager\\Filament\\$id\\Pages"
        );

        if ($panel->getId() === 'server') {
            $panel->pages([
                AcOverviewPage::class,
                AcModsPage::class,
                AcSetupPage::class,
            ]);
        }
    }

    public function boot(Panel $panel): void {}
}
