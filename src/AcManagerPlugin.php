<?php

namespace AcManager;

use AcManager\Filament\Server\Pages\AcLinksPage;
use AcManager\Filament\Server\Pages\AcModsPage;
use AcManager\Filament\Server\Pages\AcOverviewPage;
use AcManager\Filament\Server\Pages\AcSetupPage;
use AcManager\Support\CmSettings;
use App\Contracts\Plugins\HasPluginSettings;
use Filament\Contracts\Plugin;
use Filament\Panel;

class AcManagerPlugin implements HasPluginSettings, Plugin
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
                AcLinksPage::class,
                AcSetupPage::class,
            ]);
        }
    }

    public function boot(Panel $panel): void {}

    /* Admin settings (Admin > Plugins > Settings): where the content bucket is. */

    public function getSettingsForm(): array
    {
        return CmSettings::form();
    }

    public function getSettingsFormData(): array
    {
        return CmSettings::data();
    }

    public function saveSettings(array $data): void
    {
        CmSettings::save($data);
    }
}
