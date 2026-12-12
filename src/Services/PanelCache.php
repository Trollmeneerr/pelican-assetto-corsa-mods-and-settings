<?php

namespace AcManager\Services;

use AcManager\Support\Fs;
use App\Models\Server;

/**
 * Manages persistent panel-side cache for mod metadata and thumbnail images.
 * Keeps car names, specs, skins, track layouts and thumbnails on the panel host's disk
 * so page loads do not need to contact the remote Wings node.
 */
final class PanelCache
{
    private string $base;

    public function __construct(private string $uuid)
    {
        $this->base = storage_path('app/ac-manager/' . $uuid . '/cache');
    }

    public static function forServer(Server|string $server): self
    {
        $uuid = $server instanceof Server ? $server->uuid : (string) $server;

        return new self($uuid);
    }

    public function catalogPath(): string
    {
        return $this->base . '/catalog.json';
    }

    public function enabledMarkerPath(): string
    {
        return $this->base . '/enabled';
    }

    /**
     * Caching is opt-in: returns true only if explicitly enabled for this server.
     */
    public function isEnabled(): bool
    {
        return is_file($this->enabledMarkerPath());
    }

    public function setEnabled(bool $enabled): void
    {
        @mkdir($this->base, 0755, true);
        if ($enabled) {
            @touch($this->enabledMarkerPath());
        } else {
            @unlink($this->enabledMarkerPath());
        }
    }

    public function hasCatalog(): bool
    {
        return $this->isEnabled() && is_file($this->catalogPath()) && filesize($this->catalogPath()) > 2;
    }

    /** @return array{cars:list<array<string,mixed>>,tracks:list<array<string,mixed>>,usedCars?:list<string>}|null */
    public function getCatalog(): ?array
    {
        $file = $this->catalogPath();
        if (! is_file($file)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($file), true);

        return is_array($data) ? $data : null;
    }

    public function saveCatalog(array $catalog): void
    {
        @mkdir($this->base, 0755, true);
        $file = $this->catalogPath();
        $tmp = $file . '.' . getmypid() . '.' . bin2hex(random_bytes(4)) . '.tmp';
        file_put_contents($tmp, json_encode($catalog, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        rename($tmp, $file);
    }

    public function updateUsedCars(array $usedCars): void
    {
        $cat = $this->getCatalog();
        if ($cat !== null) {
            $cat['usedCars'] = array_values(array_unique(array_filter($usedCars)));
            $this->saveCatalog($cat);
        }
    }

    public function forgetCatalog(): void
    {
        @unlink($this->catalogPath());
    }

    public function thumbDir(): string
    {
        return $this->base . '/thumbs';
    }

    public function thumbPath(string $rel): string
    {
        $rel = ltrim(str_replace('\\', '/', $rel), '/');
        if (preg_match('#(^|/)\.\.(/|$)#', $rel) || str_contains($rel, "\0")) {
            throw new \InvalidArgumentException('Bad cache path.');
        }

        return $this->thumbDir() . '/' . $rel;
    }

    public function hasThumb(string $rel): bool
    {
        if (! $this->isEnabled()) {
            return false;
        }

        $p = $this->thumbPath($rel);

        return is_file($p) && filesize($p) > 0;
    }

    public function is404(string $rel, int $ttl = 3600): bool
    {
        if (! $this->isEnabled()) {
            return false;
        }

        $marker = $this->thumbPath($rel) . '.404';
        if (is_file($marker)) {
            if (filemtime($marker) > (time() - $ttl)) {
                return true;
            }
            @unlink($marker);
        }

        return false;
    }

    public function mark404(string $rel): void
    {
        $marker = $this->thumbPath($rel) . '.404';
        @mkdir(dirname($marker), 0755, true);
        @touch($marker);
    }

    public function clear404(string $rel): void
    {
        @unlink($this->thumbPath($rel) . '.404');
    }

    public function saveThumb(string $rel, string $data): string
    {
        $p = $this->thumbPath($rel);
        @mkdir(dirname($p), 0755, true);
        $tmp = $p . '.' . getmypid() . '.tmp';
        file_put_contents($tmp, $data);
        rename($tmp, $p);
        @unlink($p . '.404');

        return $p;
    }

    public function copyThumb(string $rel, string $sourcePath): bool
    {
        if (! is_file($sourcePath) || filesize($sourcePath) === 0) {
            return false;
        }
        $p = $this->thumbPath($rel);
        @mkdir(dirname($p), 0755, true);
        $ok = @copy($sourcePath, $p);
        if ($ok) {
            @unlink($p . '.404');
        }

        return (bool) $ok;
    }

    public function deleteCar(string $carId): void
    {
        Fs::rrmdir($this->thumbDir() . '/content/cars/' . $carId);
        $cat = $this->getCatalog();
        if ($cat !== null && isset($cat['cars'])) {
            $cat['cars'] = array_values(array_filter($cat['cars'], fn ($c) => ($c['id'] ?? '') !== $carId));
            if (isset($cat['usedCars'])) {
                $cat['usedCars'] = array_values(array_filter($cat['usedCars'], fn ($id) => $id !== $carId));
            }
            $this->saveCatalog($cat);
        }
    }

    public function deleteTrack(string $trackId): void
    {
        Fs::rrmdir($this->thumbDir() . '/content/tracks/' . $trackId);
        $cat = $this->getCatalog();
        if ($cat !== null && isset($cat['tracks'])) {
            $cat['tracks'] = array_values(array_filter($cat['tracks'], fn ($t) => ($t['id'] ?? '') !== $trackId));
            $this->saveCatalog($cat);
        }
    }

    public function deleteSkin(string $carId, string $skinId): void
    {
        Fs::rrmdir($this->thumbDir() . "/content/cars/$carId/skins/$skinId");
        $cat = $this->getCatalog();
        if ($cat !== null && isset($cat['cars'])) {
            foreach ($cat['cars'] as &$car) {
                if (($car['id'] ?? '') === $carId && isset($car['skins'])) {
                    $car['skins'] = array_values(array_filter($car['skins'], fn ($s) => $s !== $skinId));
                }
            }
            unset($car);
            $this->saveCatalog($cat);
        }
    }

    public function deleteWeather(string $weatherId): void
    {
        Fs::rrmdir($this->thumbDir() . '/content/weather/' . $weatherId);
        $cat = $this->getCatalog();
        if ($cat !== null && isset($cat['weather'])) {
            $cat['weather'] = array_values(array_filter($cat['weather'], fn ($w) => ($w['id'] ?? '') !== $weatherId));
            $this->saveCatalog($cat);
        }
    }

    public function clearAllThumbs(): void
    {
        Fs::rrmdir($this->thumbDir());
    }

    public function clearAll(): void
    {
        $this->forgetCatalog();
        $this->clearAllThumbs();
    }

    /**
     * Collects primary preview and badge thumbnail paths from the catalog.
     * @return list<string>
     */
    public static function collectPrimaryThumbnailPaths(array $catalog): array
    {
        $paths = [];
        foreach ($catalog['cars'] ?? [] as $car) {
            $id = $car['id'] ?? '';
            if ($id === '') {
                continue;
            }
            if (! empty($car['skins'][0])) {
                $paths[] = "content/cars/{$id}/skins/{$car['skins'][0]}/preview.jpg";
            }
            if (! empty($car['badge'])) {
                $paths[] = (string) $car['badge'];
            }
        }
        foreach ($catalog['tracks'] ?? [] as $track) {
            foreach ($track['layouts'] ?? [] as $layout) {
                if (! empty($layout['preview'])) {
                    $paths[] = (string) $layout['preview'];
                }
                if (! empty($layout['outline'])) {
                    $paths[] = (string) $layout['outline'];
                }
            }
        }
        foreach ($catalog['weather'] ?? [] as $weather) {
            if (! empty($weather['preview'])) {
                $paths[] = (string) $weather['preview'];
            }
        }

        return array_values(array_unique($paths));
    }

    /**
     * Collects all thumbnail paths (primary + every single skin for all cars).
     * @return list<string>
     */
    public static function collectAllThumbnailPaths(array $catalog): array
    {
        $paths = self::collectPrimaryThumbnailPaths($catalog);
        foreach ($catalog['cars'] ?? [] as $car) {
            $id = $car['id'] ?? '';
            if ($id === '') {
                continue;
            }
            foreach ($car['skins'] ?? [] as $skin) {
                $paths[] = "content/cars/{$id}/skins/{$skin}/preview.jpg";
            }
        }

        return array_values(array_unique($paths));
    }

    /**
     * Warms up missing thumbnails in parallel using WingsClient.
     * @param list<string> $paths
     * @return int Number of newly downloaded thumbnails saved to disk
     */
    public function warmup(WingsClient $wings, array $paths): int
    {
        $missing = [];
        foreach ($paths as $path) {
            $path = ltrim($path, '/');
            if (preg_match('#(^|/)\.\.(/|$)#', $path)) {
                continue;
            }
            if (! $this->hasThumb($path) && ! $this->is404($path)) {
                $missing[$path] = $path;
            }
        }

        if (! $missing) {
            return 0;
        }

        $results = $wings->readMany($missing, 6_000_000);
        $saved = 0;
        foreach ($results as $path => $content) {
            if ($content !== null && $content !== '') {
                $this->saveThumb($path, $content);
                $saved++;
            } else {
                $this->mark404($path);
            }
        }

        return $saved;
    }

    /**
     * Copies thumbnails directly from an extracted archive on the panel host into the cache
     * so newly installed mods are cached without contacting Wings.
     */
    public function cacheFromExtracted(string $kind, string $name, string $root, string $src): void
    {
        if (! is_dir($src)) {
            return;
        }

        if ($kind === 'car') {
            // Badge
            $badge = self::findFileCaseInsensitive($src, ['ui', 'badge.png']);
            if ($badge !== null) {
                $this->copyThumb("content/cars/$name/ui/badge.png", $badge);
            }

            // Skins
            $skinsDir = self::findFileCaseInsensitive($src, ['skins']);
            if ($skinsDir !== null && is_dir($skinsDir)) {
                foreach (scandir($skinsDir) ?: [] as $skinEntry) {
                    if ($skinEntry === '.' || $skinEntry === '..') {
                        continue;
                    }
                    $skinPath = $skinsDir . '/' . $skinEntry;
                    if (is_dir($skinPath)) {
                        $preview = self::findFileCaseInsensitive($skinPath, ['preview.jpg'])
                            ?? self::findFileCaseInsensitive($skinPath, ['preview.png']);
                        if ($preview !== null) {
                            $this->copyThumb("content/cars/$name/skins/$skinEntry/preview.jpg", $preview);
                        }
                    }
                }
            }
        } elseif ($kind === 'track') {
            $uiDir = self::findFileCaseInsensitive($src, ['ui']);
            if ($uiDir !== null && is_dir($uiDir)) {
                // Root layout
                $preview = self::findFileCaseInsensitive($uiDir, ['preview.png'])
                    ?? self::findFileCaseInsensitive($uiDir, ['preview.jpg']);
                if ($preview !== null) {
                    $this->copyThumb("content/tracks/$name/ui/preview.png", $preview);
                }
                $outline = self::findFileCaseInsensitive($uiDir, ['outline.png']);
                if ($outline !== null) {
                    $this->copyThumb("content/tracks/$name/ui/outline.png", $outline);
                }

                // Sub-layouts
                foreach (scandir($uiDir) ?: [] as $layoutEntry) {
                    if ($layoutEntry === '.' || $layoutEntry === '..') {
                        continue;
                    }
                    $layoutPath = $uiDir . '/' . $layoutEntry;
                    if (is_dir($layoutPath)) {
                        $lPreview = self::findFileCaseInsensitive($layoutPath, ['preview.png'])
                            ?? self::findFileCaseInsensitive($layoutPath, ['preview.jpg']);
                        if ($lPreview !== null) {
                            $this->copyThumb("content/tracks/$name/ui/$layoutEntry/preview.png", $lPreview);
                        }
                        $lOutline = self::findFileCaseInsensitive($layoutPath, ['outline.png']);
                        if ($lOutline !== null) {
                            $this->copyThumb("content/tracks/$name/ui/$layoutEntry/outline.png", $lOutline);
                        }
                    }
                }
            }
        } elseif ($kind === 'skin') {
            $car = '';
            if (preg_match('#^content/cars/([^/]+)/skins#i', $root, $m)) {
                $car = $m[1];
            }
            if ($car !== '') {
                $preview = self::findFileCaseInsensitive($src, ['preview.jpg'])
                    ?? self::findFileCaseInsensitive($src, ['preview.png']);
                if ($preview !== null) {
                    $this->copyThumb("content/cars/$car/skins/$name/preview.jpg", $preview);
                }
            }
        } elseif ($kind === 'weather') {
            $preview = self::findFileCaseInsensitive($src, ['preview.png'])
                ?? self::findFileCaseInsensitive($src, ['preview.jpg'])
                ?? self::findFileCaseInsensitive($src, ['preview.webp'])
                ?? self::findFileCaseInsensitive($src, ['preview.jpeg']);
            if ($preview !== null) {
                $ext = strtolower(pathinfo($preview, PATHINFO_EXTENSION));
                $this->copyThumb("content/weather/$name/preview.$ext", $preview);
            }
        }
    }

    /** Case-insensitive file search in a directory. */
    private static function findFileCaseInsensitive(string $base, array $segments): ?string
    {
        $current = $base;
        foreach ($segments as $segment) {
            if (! is_dir($current)) {
                return null;
            }
            $target = strtolower($segment);
            $found = null;
            foreach (scandir($current) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                if (strtolower($entry) === $target) {
                    $found = $entry;
                    break;
                }
            }
            if ($found === null) {
                return null;
            }
            $current .= '/' . $found;
        }

        return is_file($current) || is_dir($current) ? $current : null;
    }
}

