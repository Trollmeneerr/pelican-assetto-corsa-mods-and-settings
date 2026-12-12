<?php

namespace AcManager\Filament\Server\Pages\Concerns;

use AcManager\Services\Catalog;
use AcManager\Support\Access;
use App\Models\Server;
use Filament\Facades\Filament;

/** Shared bits of the three AC pages: which server, who may do what, the installed-content catalog, preview image URLs. */
trait InteractsWithAcServer
{
    /** Catalog for this request only; the real caching happens in Catalog::get(). */
    protected ?array $acCatalog = null;

    protected ?string $acCatalogError = null;

    /** AC servers only, readable files required, and never while the server is in a conflict state (installing, transferring, ...). */
    public static function canAccess(): bool
    {
        $server = Filament::getTenant();

        return $server instanceof Server
            && ! $server->isInConflictState()
            && Access::isAcServer($server)
            && Access::allows($server, auth()->user(), ['file.read-content']);
    }

    protected function acServer(): Server
    {
        /** @var Server $server */
        $server = Filament::getTenant();

        return $server;
    }

    protected function can(array $permissions): bool
    {
        return Access::allows($this->acServer(), auth()->user(), $permissions);
    }

    protected function canWrite(): bool
    {
        return $this->can(['file.create', 'file.update']);
    }

    protected function canDelete(): bool
    {
        return $this->can(['file.create', 'file.update', 'file.delete']);
    }

    protected function canRestart(): bool
    {
        return $this->can(['control.restart']);
    }

    /** @return array{cars:list<array>,tracks:list<array>,weather:list<array>,usedCars:list<string>} */
    protected function catalog(bool $refresh = false): array
    {
        if ($this->acCatalog === null || $refresh) {
            try {
                $this->acCatalog = Catalog::get($this->acServer(), $refresh);
                $this->acCatalogError = null;
            } catch (\Throwable $e) {
                report($e);
                $this->acCatalog = ['cars' => [], 'tracks' => [], 'weather' => [], 'usedCars' => []];
                $this->acCatalogError = 'Could not read the installed content from the game server node (' . class_basename($e) . ').';
            }
        }

        return $this->acCatalog;
    }

    protected function apiBase(): string
    {
        return url('/ac-manager/' . $this->acServer()->uuid);
    }

    protected function thumb(?string $path): ?string
    {
        if (! $path || ! $this->showImages()) {
            return null;
        }

        return $this->apiBase() . '/file?path=' . rawurlencode($path);
    }

    protected function carThumbPath(array $car, ?string $skin = null): ?string
    {
        $skin = $skin ?: ($car['skins'][0] ?? null);

        return $skin ? 'content/cars/' . $car['id'] . '/skins/' . $skin . '/preview.jpg' : null;
    }

    protected function trackThumbPath(array $track, ?string $layout = null): ?string
    {
        $layouts = $track['layouts'] ?? [];
        foreach ($layouts as $l) {
            if ($layout !== null && $l['id'] === $layout) {
                return $l['preview'] ?? null;
            }
        }

        return $layouts[0]['preview'] ?? null;
    }

    /** Preview images can be switched off per browser session for slow connections. */
    protected function showImages(): bool
    {
        return (bool) session('acm.showImages', true);
    }

    protected function toggleImages(): void
    {
        session(['acm.showImages' => ! $this->showImages()]);
    }
}
