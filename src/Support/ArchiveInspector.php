<?php

namespace AcManager\Support;

/**
 * Reads an uploaded archive's table of contents before anything is unpacked, and refuses archives that
 * could write outside the job folder or fill the disk: absolute paths, ".." segments, symlinks, hard links,
 * device files, or more unpacked data than the upload limit. This keeps installs safe even where the panel
 * only has BusyBox tar or an old 7-Zip, which do not guard against these themselves.
 */
final class ArchiveInspector
{
    /**
     * @return array{files:int, bytes:int}
     *
     * @throws \RuntimeException when the archive is unsafe, too big or cannot be read
     */
    public static function inspect(string $archive, int $maxBytes): array
    {
        $entries = preg_match('/\.(tar|tar\.gz|tgz)$/i', $archive) ? self::tarEntries($archive) : self::sevenZipEntries($archive);
        if ($entries === []) {
            throw new \RuntimeException('The archive is empty or could not be read.');
        }

        $bytes = 0;
        foreach ($entries as $entry) {
            self::checkPath($entry['path']);
            if (! in_array($entry['type'], ['file', 'dir'], true)) {
                throw new \RuntimeException('The archive contains a link or special file ("' . self::shown($entry['path']) . '"), which is not allowed.');
            }
            $bytes += max(0, $entry['size']);
            if ($bytes > $maxBytes) {
                throw new \RuntimeException('This upload is larger than ' . (int) round($maxBytes / 1024 ** 3) . ' GB once unpacked.');
            }
        }

        return ['files' => count($entries), 'bytes' => $bytes];
    }

    public static function checkPath(string $path): void
    {
        $p = str_replace('\\', '/', $path);
        if ($p === '' || str_starts_with($p, '/') || preg_match('#^[A-Za-z]:#', $p) || str_contains($p, "\0")) {
            throw new \RuntimeException('The archive contains an absolute path ("' . self::shown($path) . '"), which is not allowed.');
        }
        foreach (explode('/', $p) as $segment) {
            if ($segment === '..') {
                throw new \RuntimeException('The archive contains a path that points outside its folder ("' . self::shown($path) . '").');
            }
        }
    }

    /** @return list<array{path:string,type:string,size:int}> */
    private static function tarEntries(string $archive): array
    {
        // Names and types come from two listings: "tar -t" gives exact names, "tar -tv" gives type and size.
        [$code, $names] = Shell::run(['tar', '-tf', $archive], null, 600, false);
        if ($code !== 0) {
            throw new \RuntimeException('Could not read the archive: ' . trim(substr($names, -300)));
        }
        [$code, $long] = Shell::run(['tar', '-tvf', $archive], null, 600, false);
        if ($code !== 0) {
            throw new \RuntimeException('Could not read the archive: ' . trim(substr($long, -300)));
        }

        $names = array_values(array_filter(explode("\n", $names), fn ($l) => $l !== ''));
        $long = array_values(array_filter(explode("\n", $long), fn ($l) => $l !== ''));
        if (count($names) !== count($long)) {
            throw new \RuntimeException('The archive listing could not be checked (unusual file names).');
        }

        $out = [];
        foreach ($long as $i => $line) {
            // GNU:     -rw-r--r-- user/group   1234 2026-01-01 12:00 name
            // BusyBox: -rw-r--r-- 0/0          1234 2026-01-01 12:00:00 name
            if (! preg_match('/^(\S)\S*\s+\S+\s+(\d+)\s/', $line, $m)) {
                throw new \RuntimeException('The archive listing could not be checked.');
            }
            $out[] = [
                'path' => rtrim($names[$i], '/') === '' ? $names[$i] : rtrim($names[$i], '/'),
                'type' => match ($m[1]) {
                    '-' => 'file',
                    'd' => 'dir',
                    default => 'link',
                },
                'size' => (int) $m[2],
            ];
        }

        return $out;
    }

    /** @return list<array{path:string,type:string,size:int}> */
    private static function sevenZipEntries(string $archive): array
    {
        $bin = Shell::which('7zz', '7z', '7za', '7zr');
        if ($bin === null) {
            throw new \RuntimeException('The panel host needs 7-Zip installed (apt install p7zip-full p7zip-rar).');
        }
        // A dummy password stops 7-Zip from waiting for input on encrypted archives.
        [$code, $out] = Shell::run([$bin, 'l', '-slt', '-pacm-no-password', $archive], null, 600, false);
        if ($code !== 0) {
            throw new \RuntimeException('Could not read the archive (it may be damaged or password protected): ' . trim(substr($out, -300)));
        }

        // Entries follow the "----------" line, as blocks of "Key = value" lines separated by blank lines.
        $pos = strpos($out, "\n----------\n");
        if ($pos === false) {
            return [];
        }
        $entries = [];
        foreach (preg_split('/\n\s*\n/', substr($out, $pos + 12)) as $block) {
            $f = [];
            foreach (explode("\n", $block) as $line) {
                if (preg_match('/^([A-Za-z ]+?) = (.*)$/', $line, $m)) {
                    $f[$m[1]] = $m[2];
                }
            }
            if (! isset($f['Path'])) {
                continue;
            }
            $attrs = (string) ($f['Attributes'] ?? '');
            $isDir = ($f['Folder'] ?? '') === '+' || str_starts_with($attrs, 'D');
            $isLink = trim((string) ($f['Symbolic Link'] ?? '')) !== ''
                || trim((string) ($f['Hard Link'] ?? '')) !== ''
                || preg_match('/(^|\s)[lcbps][rwxsStT-]{9}(\s|$)/', $attrs) === 1;
            $entries[] = [
                'path' => $f['Path'],
                'type' => $isLink ? 'link' : ($isDir ? 'dir' : 'file'),
                'size' => (int) ($f['Size'] ?? 0),
            ];
        }

        return $entries;
    }

    private static function shown(string $path): string
    {
        return mb_substr(preg_replace('/[\x00-\x1f]/', '?', $path) ?? '', 0, 120);
    }
}
