<?php

namespace AcManager\Services;

use AcManager\Support\ArchiveInspector;
use AcManager\Support\ArchiveScanner;
use AcManager\Support\Fs;
use AcManager\Support\JobStore;
use AcManager\Support\ServerSlim;
use AcManager\Support\Shell;

/**
 * Two-step install, both steps run in a background process:
 *  prepare(): unpack the uploaded archive on the panel host and work out what is inside (a "plan")
 *  install(): upload each chosen item in full to the content bucket (when set up), strip it to what the game
 *             server needs, repack it, send it to the node over the Wings API and unpack it there
 */
final class ModInstaller
{
    public function __construct(private JobStore $jobs) {}

    /** Largest upload accepted, measured unpacked. Configured in config/assetto-corsa-manager.php. */
    public static function maxBytes(): int
    {
        return max(1, (int) config('assetto-corsa-manager.max_upload_gb', 40)) * 1024 ** 3;
    }

    public static function maxLabel(): string
    {
        return (int) round(self::maxBytes() / 1024 ** 3) . ' GB';
    }

    public function prepare(string $jobId, WingsClient $wings): void
    {
        $job = $this->jobs->get($jobId) ?? throw new \RuntimeException('Job not found.');
        $dir = $this->jobs->dir($jobId);
        $dest = $dir . '/extracted';

        if (($job['source'] ?? 'archive') === 'folder') {
            // Folder uploads arrive already unpacked, straight into extracted/.
            $this->jobs->patch($jobId, ['phase' => 'extracting', 'message' => 'Looking at the uploaded folder']);
            @mkdir($dest, 0700, true);
        } else {
            $archive = $dir . '/' . $job['archive'];
            $this->jobs->patch($jobId, ['phase' => 'extracting', 'message' => 'Checking archive']);
            // Refuses links, absolute or ".." paths and oversized content before anything touches the disk.
            $listed = ArchiveInspector::inspect($archive, self::maxBytes());
            $need = max((int) (filesize($archive) * 2.5), $listed['bytes'] * 2) + 2 * 1024 ** 3;
            $free = @disk_free_space($dir);
            if ($free !== false && $free < $need) {
                throw new \RuntimeException(sprintf(
                    'Not enough free disk space on the panel host to unpack this archive: about %s is needed, %s is free.',
                    self::human($need),
                    self::human((int) $free)
                ));
            }

            $this->jobs->patch($jobId, ['phase' => 'extracting', 'message' => 'Unpacking archive']);
            @mkdir($dest, 0700, true);
            [$code, $out] = self::extract($archive, $dest);
            if ($code !== 0) {
                throw new \RuntimeException('Could not unpack the archive: ' . trim(substr($out, -300)));
            }
            @unlink($archive);
        }
        Fs::stripLinks($dest);
        if (Fs::size($dest) > self::maxBytes()) {
            throw new \RuntimeException('This upload is larger than ' . self::maxLabel() . ' once unpacked.');
        }

        $items = ArchiveScanner::scan($dest);
        if (! $items) {
            throw new \RuntimeException('No Assetto Corsa content was found in this archive.');
        }

        $fallback = Fs::safeName(preg_replace('/\.(tar\.gz|tgz|tar|zip|7z|rar)$/i', '', (string) ($job['name'] ?? '')) ?? '');
        $plan = [];
        foreach ($items as $i => $item) {
            $car = $item['car'] !== null ? Fs::safeName($item['car']) : '';
            $root = match ($item['kind']) {
                'car' => 'content/cars',
                'track' => 'content/tracks',
                'weather' => 'content/weather',
                'skin' => $car !== '' ? "content/cars/$car/skins" : '',
                default => '',
            };
            $abs = $item['rel'] === '' ? $dest : $dest . '/' . $item['rel'];
            $plan[] = [
                'id' => $i,
                'kind' => $item['kind'],
                'name' => $item['kind'] === 'other' ? '' : (Fs::safeName($item['name'] ?? '') ?: $fallback),
                'rel' => $item['rel'],
                'root' => $root,
                'sizeMb' => (int) round(Fs::size($abs) / 1048576),
                'exists' => false,
                'include' => true,
                'action' => 'install',
            ];
        }

        $roots = [];
        foreach ($plan as $p) {
            if ($p['root'] !== '') {
                $roots[$p['root']] = $p['root'];
            }
        }
        $existing = [];
        foreach ($wings->listMany($roots) as $root => $list) {
            foreach ($list as $entry) {
                $existing[$root][(string) $entry['name']] = true;
            }
        }
        foreach ($plan as &$p) {
            if ($p['kind'] !== 'other' && isset($existing[$p['root']][$p['name']])) {
                $p['exists'] = true;
                $p['action'] = 'skip';
            }
        }
        unset($p);

        $this->jobs->patch($jobId, ['phase' => 'ready', 'message' => '', 'plan' => $plan]);
    }

    public function install(string $jobId, WingsClient $wings, ?string $serverUuid = null): void
    {
        $job = $this->jobs->get($jobId) ?? throw new \RuntimeException('Job not found.');
        $dir = $this->jobs->dir($jobId);
        $plan = $job['plan'];
        $todo = array_keys(array_filter($plan, fn ($p) => $p['include']));
        $summary = ['installed' => 0, 'skipped' => 0];

        foreach ($todo as $step => $n) {
            $item = &$plan[$n];
            $label = $item['name'] !== '' ? $item['name'] : 'files';
            $this->jobs->patch($jobId, [
                'phase' => 'installing',
                'message' => 'Installing ' . $label . ' (' . ($step + 1) . ' of ' . count($todo) . ')',
                'progress' => (int) round($step / max(1, count($todo)) * 100),
            ]);

            $root = $item['root'];
            $name = $item['name'];
            if ($root === '' || ! self::validRoot($root) || ($item['kind'] !== 'other' && $name === '')) {
                $item['result'] = 'No destination chosen';
                $summary['skipped']++;

                continue;
            }
            if ($item['kind'] !== 'other' && in_array($name, $wings->dirs($root), true)) {
                if ($item['action'] === 'replace') {
                    $wings->delete($root, [$name]);
                } elseif ($item['action'] !== 'merge') {
                    $item['result'] = 'Already installed, skipped';
                    $summary['skipped']++;

                    continue;
                }
            }

            $src = $item['rel'] === '' ? $dir . '/extracted' : $dir . '/extracted/' . $item['rel'];
            if ($serverUuid !== null) {
                try {
                    PanelCache::forServer($serverUuid)->cacheFromExtracted($item['kind'], $name, $root, $src);
                } catch (\Throwable) {
                }
            }
            // Full item to the bucket (players download it there), only the essentials to the server.
            $note = $this->toBucket($jobId, $item, $src, $root, $name, $label);
            $this->jobs->patch($jobId, ['message' => 'Installing ' . $label . ' on the server (' . ($step + 1) . ' of ' . count($todo) . ')']);
            $this->push($wings, $dir, $src, $root, $item['kind'] === 'other' ? '' : $name, $jobId . '-' . $n);
            $item['result'] = 'Installed' . ($note !== '' ? ' (' . $note . ')' : '');
            $summary['installed']++;
        }
        unset($item);

        Fs::rrmdir($dir . '/extracted');
        $this->jobs->patch($jobId, [
            'phase' => 'done',
            'plan' => $plan,
            'progress' => 100,
            'message' => sprintf('%d installed, %d skipped', $summary['installed'], $summary['skipped']),
        ]);
    }

    /**
     * Uploads the full item to the content bucket, then strips the local copy down to what the game server needs
     * (ServerSlim). Without storage, or if the upload fails, nothing is stripped: the server gets the full item.
     *
     * @return string a short note for the result line
     */
    private function toBucket(string $jobId, array $item, string $src, string $root, string $name, string $label): string
    {
        if (! in_array($item['kind'], ['car', 'track', 'weather', 'skin'], true)) {
            return '';
        }
        $s3 = S3Content::fromConfig();
        if (! $s3->configured()) {
            return '';
        }
        try {
            $car = $item['kind'] === 'skin' ? (explode('/', $root)[2] ?? null) : null;
            $prefix = $s3->itemPrefix($item['kind'], $name, $car);
            if ($item['action'] === 'replace') {
                $s3->deletePrefix($prefix);
            }
            $last = 0;
            $s3->uploadDir($src, $prefix, function (int $done, int $total) use ($jobId, $label, &$last) {
                if (time() - $last >= 2) {
                    $last = time();
                    $this->jobs->patch($jobId, ['message' => 'Uploading ' . $label . ' to the bucket (' . (int) ($total ? $done * 100 / $total : 100) . '%)']);
                }
            });
        } catch (\Throwable $e) {
            report($e);

            return 'full files on the server: the upload to the bucket failed';
        }
        $saved = ServerSlim::prune($src, $item['kind']);

        return 'full files in the bucket' . ($saved > 0 ? ', ' . self::human($saved) . ' kept off the server' : '');
    }

    public static function human(int $bytes): string
    {
        if ($bytes < 1024 ** 2) {
            return 'under 1 MB';
        }

        return $bytes >= 1024 ** 3 ? round($bytes / 1024 ** 3, 1) . ' GB' : (int) round($bytes / 1024 ** 2) . ' MB';
    }

    public static function validRoot(string $root): bool
    {
        return (bool) preg_match('#^[A-Za-z0-9 _.\-]+(/[A-Za-z0-9 _.\-]+)*$#', $root) && ! preg_match('#(^|/)\.\.?(/|$)#', $root);
    }

    private function push(WingsClient $wings, string $dir, string $src, string $root, string $name, string $token): void
    {
        $tmpName = '.acm-' . $token . '.tgz';
        $tgz = $dir . '/' . $tmpName;
        if ($name === '') {
            $argv = ['tar', '-czf', $tgz, '-C', $src, '.'];
        } else {
            $stage = $dir . '/stage-' . $token;
            @mkdir($stage, 0700, true);
            rename($src, $stage . '/' . $name);
            $argv = ['tar', '-czf', $tgz, '-C', $stage, $name];
        }
        [$code, $out] = Shell::run($argv);
        if ($code !== 0) {
            throw new \RuntimeException('Could not repack files: ' . trim(substr($out, -300)));
        }

        $handle = fopen($tgz, 'rb');
        try {
            $wings->write($root . '/' . $tmpName, $handle);
            $wings->decompress($root, $tmpName);
        } finally {
            is_resource($handle) && fclose($handle);
            try {
                $wings->delete($root, [$tmpName]);
            } catch (\Throwable) {
            }
            @unlink($tgz);
            isset($stage) && Fs::rrmdir($stage);
        }
    }

    /** @return array{0:int,1:string} */
    public static function extract(string $archive, string $dest): array
    {
        $lower = strtolower($archive);
        if (preg_match('/\.(tar|tar\.gz|tgz)$/', $lower)) {
            return Shell::run(['tar', '-xf', $archive, '-C', $dest, '--no-same-owner']);
        }
        $bin = Shell::which('7zz', '7z', '7za', '7zr');
        if ($bin === null) {
            return [127, 'The panel host needs 7-Zip installed (apt install p7zip-full p7zip-rar).'];
        }
        [$code, $out] = Shell::run([$bin, 'x', '-y', '-bd', '-o' . $dest, $archive]);
        if ($code !== 0 && str_ends_with($lower, '.rar') && ($unrar = Shell::which('unrar', 'unrar-free'))) {
            [$code, $out] = Shell::run([$unrar, 'x', '-y', $archive, $dest . '/']);
        }

        return [$code, $out];
    }
}
