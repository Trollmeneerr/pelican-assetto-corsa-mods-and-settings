<?php

namespace AcManager\Support;

final class Fs
{
    /** Recursively delete a path without ever following symlinks. */
    public static function rrmdir(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }
        if (! is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::rrmdir($path . '/' . $entry);
            }
        }
        @rmdir($path);
    }

    /** Remove every symlink below $root (archives can contain them). Returns how many were removed. */
    public static function stripLinks(string $root): int
    {
        $removed = 0;
        foreach (scandir($root) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $p = $root . '/' . $entry;
            if (is_link($p)) {
                @unlink($p);
                $removed++;
            } elseif (is_dir($p)) {
                $removed += self::stripLinks($p);
            }
        }

        return $removed;
    }

    public static function size(string $path): int
    {
        if (is_file($path)) {
            return (int) filesize($path);
        }
        $total = 0;
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $total += self::size($path . '/' . $entry);
            }
        }

        return $total;
    }

    /** Folder names end up in URLs and on the game server's disk; keep them boring. */
    public static function safeName(string $name): string
    {
        $name = preg_replace('/[^A-Za-z0-9 _.\-]/', '_', trim($name)) ?? '';
        $name = trim($name, ". \t");

        return $name === '' ? '' : substr($name, 0, 120);
    }
}
