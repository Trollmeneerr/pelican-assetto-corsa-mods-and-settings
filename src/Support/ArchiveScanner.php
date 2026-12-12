<?php

namespace AcManager\Support;

/**
 * Looks inside an extracted archive and finds installable Assetto Corsa content:
 * cars, tracks, skins and CSP weather. Works whatever wrapper folders the author used.
 */
final class ArchiveScanner
{
    private const MAX_DEPTH = 8;

    /** @return list<array{kind:string,name:?string,car:?string,rel:string}> */
    public static function scan(string $root): array
    {
        $root = rtrim($root, '/');
        if (self::isCspClientArchive($root)) {
            throw new \RuntimeException(
                'Custom Shaders Patch (CSP) is a client-side mod installed locally by players in Content Manager. '
                . 'Do not install CSP binaries (dwrite.dll / dxgi.dll) into the server Docker container. '
                . 'Configure RainFX and CSP rules on the server via AC Server Setup > Weather (cfg/csp_extra_options.ini).'
            );
        }

        $items = [];
        self::walk($root, '', [], $items, 0);

        if (! $items && self::hasFiles($root)) {
            $items[] = ['kind' => 'other', 'name' => null, 'car' => null, 'rel' => ''];
        }

        return $items;
    }

    public static function isCspClientArchive(string $root): bool
    {
        return self::find($root, ['dwrite.dll']) !== null
            || self::find($root, ['dxgi.dll']) !== null;
    }

    private static function walk(string $abs, string $rel, array $trail, array &$items, int $depth): void
    {
        $kind = self::classify($abs);
        if ($kind === null && count($trail) >= 2 && strtolower($trail[count($trail) - 2]) === 'weather' && self::hasFiles($abs)) {
            $kind = 'weather';
        }
        if ($kind !== null) {
            $car = null;
            if ($kind === 'skin' && count($trail) >= 2 && strtolower(end($trail)) === 'skins') {
                $car = $trail[count($trail) - 2];
            }
            $items[] = ['kind' => $kind, 'name' => $rel === '' ? null : basename($rel), 'car' => $car, 'rel' => $rel];

            return;
        }
        if ($depth >= self::MAX_DEPTH) {
            return;
        }
        foreach (self::children($abs) as $child) {
            if (! $child['dir'] || $child['name'][0] === '.' || strtolower($child['name']) === '__macosx') {
                continue;
            }
            self::walk($abs . '/' . $child['name'], ltrim($rel . '/' . $child['name'], '/'), [...$trail, $child['name']], $items, $depth + 1);
        }
    }

    private static function classify(string $abs): ?string
    {
        if (self::find($abs, ['ui', 'ui_car.json']) || self::find($abs, ['data.acd']) || self::find($abs, ['data', 'car.ini'])) {
            return 'car';
        }
        if (self::isTrack($abs)) {
            return 'track';
        }
        if (self::find($abs, ['ui_skin.json']) || (self::find($abs, ['livery.png']) && self::find($abs, ['preview.jpg']))) {
            return 'skin';
        }
        if (self::find($abs, ['weather.ini']) || self::find($abs, ['colorcurves.ini']) || self::find($abs, ['clouds.ini'])) {
            return 'weather';
        }

        return null;
    }

    private static function isTrack(string $abs): bool
    {
        $ui = self::find($abs, ['ui']);
        if ($ui === null || ! is_dir($ui)) {
            return false;
        }
        if (self::find($abs, ['ui', 'ui_track.json'])) {
            return true;
        }
        foreach (self::children($ui) as $child) {
            if ($child['dir'] && self::find($ui . '/' . $child['name'], ['ui_track.json'])) {
                return true;
            }
        }

        return false;
    }

    /** Case-insensitive path lookup, because mod authors are inconsistent. */
    private static function find(string $abs, array $segments): ?string
    {
        $current = $abs;
        foreach ($segments as $segment) {
            $hit = null;
            foreach (self::children($current) as $child) {
                if (strtolower($child['name']) === strtolower($segment)) {
                    $hit = $child['name'];
                    break;
                }
            }
            if ($hit === null) {
                return null;
            }
            $current .= '/' . $hit;
        }

        return $current;
    }

    /** @return list<array{name:string,dir:bool}> */
    private static function children(string $abs): array
    {
        $out = [];
        if (! is_dir($abs)) {
            return $out;
        }
        foreach (scandir($abs) ?: [] as $name) {
            if ($name !== '.' && $name !== '..') {
                $out[] = ['name' => $name, 'dir' => is_dir($abs . '/' . $name)];
            }
        }

        return $out;
    }

    private static function hasFiles(string $abs): bool
    {
        foreach (self::children($abs) as $c) {
            if (! $c['dir'] || self::hasFiles($abs . '/' . $c['name'])) {
                return true;
            }
        }

        return false;
    }
}
