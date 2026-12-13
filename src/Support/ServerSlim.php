<?php

namespace AcManager\Support;

/**
 * The files a game server really needs from a car, skin, track or weather. The full item lives in the S3
 * bucket (players download it from there); the server only gets this set, which saves most of the space.
 *
 * AssettoServer reads: car data.acd (required, checksummed), data*.acd and collider.kn5 (checksummed); track
 * [layout/]data/surfaces.ini, models[_layout].ini, surfaces.ini and the ai/ splines. The panel pages read the
 * ui json files, badge, previews and outlines, and the skin and layout folder names. Track *.kn5 meshes are
 * left out on purpose: the server only uses them for an optional checksum.
 */
final class ServerSlim
{
    private const UI_FILES = ['ui_track.json', 'preview.png', 'outline.png'];

    private const SKIN_FILES = ['preview.jpg', 'preview.png', 'ui_skin.json'];

    /**
     * Whether a file is kept on the server.
     *
     * @param  string  $kind  car, skin, track or weather
     * @param  string  $rel  path inside the item's own folder, "/"-separated (e.g. "skins/red/preview.jpg")
     */
    public static function keep(string $kind, string $rel): bool
    {
        $rel = ltrim(str_replace('\\', '/', $rel), '/');
        $p = explode('/', strtolower($rel));
        $n = count($p);

        return match ($kind) {
            'car' => self::keepCar($p, $n),
            'skin' => $n === 1 && in_array($p[0], self::SKIN_FILES, true),
            'track' => self::keepTrack($p, $n),
            'weather' => true,
            default => true,   // unknown kinds are never pruned
        };
    }

    /** Folders that stay even when every file in them is pruned (skin names and track layouts are folder names). */
    public static function keepDir(string $kind, string $rel): bool
    {
        $p = explode('/', strtolower(trim(str_replace('\\', '/', $rel), '/')));

        return match ($kind) {
            'car' => ($p[0] === 'skins' && count($p) <= 2) || ($p[0] === 'ui' && count($p) === 1),
            'track' => in_array($p[0], ['ui', 'ai', 'data'], true) || in_array($p[1] ?? '', ['ai', 'data', 'ui'], true),
            default => true,
        };
    }

    private static function keepCar(array $p, int $n): bool
    {
        if ($n === 1) {
            return (bool) preg_match('/^data[^\/]*\.acd$/', $p[0]) || $p[0] === 'data.acd.disabled' || $p[0] === 'collider.kn5';
        }
        if ($p[0] === 'data') {
            return true;   // unpacked car data (some mods ship it instead of data.acd); tiny
        }
        if ($p[0] === 'ui' && $n === 2) {
            return in_array($p[1], ['ui_car.json', 'badge.png'], true);
        }

        return $p[0] === 'skins' && $n === 3 && in_array($p[2], self::SKIN_FILES, true);
    }

    private static function keepTrack(array $p, int $n): bool
    {
        if ($n === 1) {
            return (bool) preg_match('/^models[^\/]*\.ini$/', $p[0]) || $p[0] === 'surfaces.ini';
        }
        $last = $p[$n - 1];
        // data/*.ini and the AI traffic splines (fast_lane*.ai, fast_lane.aip, config.yml) in ai/, at the top or in a
        // layout folder. pit_lane.ai, ideal_line.ai and ray.opt are client-only.
        $folder = $n === 2 ? $p[0] : ($n === 3 ? $p[1] : '');
        if ($folder === 'data') {
            // surfaces.ini.disabled / .bak: the Setup page's track-checksum bypass moves surfaces.ini there and back
            return str_ends_with($last, '.ini') || in_array($last, ['surfaces.ini.disabled', 'surfaces.ini.bak'], true);
        }
        if ($folder === 'ai') {
            return str_starts_with($last, 'fast_lane') || $last === 'config.yml';
        }
        // ui/<file>, ui/<layout>/<file>, <layout>/ui/<file>
        if (! in_array($last, self::UI_FILES, true)) {
            return false;
        }

        return ($p[0] === 'ui' && ($n === 2 || $n === 3)) || ($n === 3 && $p[1] === 'ui');
    }

    /**
     * Removes everything the server does not need from a local copy of one item.
     *
     * @return int bytes removed
     */
    public static function prune(string $dir, string $kind): int
    {
        if (! is_dir($dir) || in_array($kind, ['weather', 'other'], true)) {
            return 0;
        }
        $removed = 0;
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $rel = substr($f->getPathname(), strlen($dir) + 1);
            if ($f->isDir() && ! $f->isLink()) {
                if (! self::keepDir($kind, $rel) && count(scandir($f->getPathname())) === 2) {
                    @rmdir($f->getPathname());
                }
            } elseif (! self::keep($kind, $rel)) {
                $removed += $f->isLink() ? 0 : (int) $f->getSize();
                @unlink($f->getPathname());
            }
        }

        return $removed;
    }
}
