<?php

namespace AcManager\Services;

use AcManager\Support\EntryList;
use AcManager\Support\Ini;
use App\Models\Server;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Yaml\Yaml;

/**
 * Content Manager download links for one server.
 *
 * Works out which cars, skins, track and weather the server uses, finds them in the content bucket, makes
 * sure each has a zip (CmPackager), and writes cfg/cm_content/content.json. AssettoServer only passes cars,
 * skins and the track on to Content Manager, so weather links go into the CM server description instead.
 */
final class CmLinks
{
    public const CONTENT_JSON = 'cfg/cm_content/content.json';

    private const MARKER_KEY = '_managedBy';

    private const MARKER = 'assetto-corsa-manager';

    private const DESC_START = '== Missing weather? Download it here ==';

    private const DESC_END = '== end of downloads ==';

    public function __construct(private string $uuid) {}

    public static function for(Server|string $server): self
    {
        return new self($server instanceof Server ? $server->uuid : $server);
    }

    /* ------------------------------------------------------------------ per-server state on the panel disk */

    public function dir(): string
    {
        $dir = storage_path('app/ac-manager/' . $this->uuid . '/cm-links');
        @mkdir($dir, 0700, true);

        return $dir;
    }

    public function isEnabled(): bool
    {
        return is_file($this->dir() . '/enabled');
    }

    public function setEnabled(bool $on): void
    {
        $on ? @touch($this->dir() . '/enabled') : @unlink($this->dir() . '/enabled');
    }

    /** @return array<string, mixed> */
    public function state(): array
    {
        $data = @json_decode((string) @file_get_contents($this->dir() . '/state.json'), true);

        return is_array($data) ? $data : [];
    }

    public function patchState(array $changes): array
    {
        $data = array_replace($this->state(), $changes);
        $file = $this->dir() . '/state.json';
        $tmp = $file . '.' . getmypid() . '.tmp';
        file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        rename($tmp, $file);

        return $data;
    }

    /** Secret part of the panel download URLs (only used when no public storage URL is set). */
    public function token(bool $rotate = false): string
    {
        $file = $this->dir() . '/token';
        $token = $rotate ? '' : trim((string) @file_get_contents($file));
        if (! preg_match('/^[a-f0-9]{64}$/', $token)) {
            $token = bin2hex(random_bytes(32));
            file_put_contents($file, $token);
            @chmod($file, 0600);
        }

        return $token;
    }

    public function proxyBase(): string
    {
        return url('/ac-content/' . $this->uuid . '/' . $this->token());
    }

    public function isRunning(): bool
    {
        $s = $this->state();

        return ($s['phase'] ?? '') === 'running' && (int) ($s['heartbeat'] ?? 0) > time() - 3600;
    }

    /** Starts a background run if links are switched on for this server and storage is set up. */
    public static function queue(Server $server, bool $force = false): bool
    {
        $links = self::for($server);
        if ((! $force && ! $links->isEnabled()) || ! S3Content::fromConfig()->configured()) {
            return false;
        }
        $links->patchState(['queuedAt' => time()]);
        $php = (new PhpExecutableFinder)->find(false) ?: 'php';
        $cmd = sprintf(
            'nohup %s %s ac-manager:cm-links %s > %s 2>&1 < /dev/null &',
            escapeshellarg($php),
            escapeshellarg(base_path('artisan')),
            escapeshellarg($server->uuid),
            escapeshellarg($links->dir() . '/run.log')
        );
        proc_close(proc_open($cmd, [], $pipes, base_path()));

        return true;
    }

    /* ------------------------------------------------------------------ the run */

    /**
     * Scans, builds missing zips (unless $build is false) and writes the links to the server.
     *
     * @return array{items:list<array>,changed:bool,warnings:list<string>}
     */
    public function run(WingsClient $wings, S3Content $s3, bool $build = true, ?callable $progress = null): array
    {
        $progress ??= fn (string $m) => null;
        $packager = new CmPackager($s3);
        $proxy = $this->proxyBase();
        $used = self::used($wings);
        $prefix = $s3->prefix();
        $warnings = [];
        $items = [];
        $content = [self::MARKER_KEY => self::MARKER];

        $link = function (string $key) use ($s3, $proxy) {
            return $s3->urlFor($key, $proxy);
        };

        // Cars and their skins
        foreach ($used['cars'] as $car => $skins) {
            $progress('Checking car ' . $car);
            $item = $s3->item('cars', $car);
            $row = ['kind' => 'car', 'id' => $car, 'size' => array_sum(array_column($item['files'], 'size'))];
            $url = $this->resolve($packager, $item, 'cars', $car, null, $item['files'], $build, $link, $progress, $row, $warnings);
            $items[] = $row;
            if ($url === null) {
                continue;
            }
            $entry = ['url' => $url];
            if ($item['version'] !== '') {
                $entry['version'] = $item['version'];
            }
            foreach ($skins as $skin) {
                $skinFiles = [];
                foreach ($item['files'] as $f) {
                    if (str_starts_with($f['rel'], 'skins/' . $skin . '/')) {
                        $skinFiles[] = ['rel' => substr($f['rel'], strlen('skins/' . $skin . '/'))] + $f;
                    }
                }
                $srow = ['kind' => 'skin', 'id' => $car . ' / ' . $skin, 'size' => array_sum(array_column($skinFiles, 'size'))];
                $skinItem = ['found' => $skinFiles !== [], 'files' => $skinFiles, 'archive' => null];
                $surl = $this->resolve($packager, $skinItem, 'skins', $car, $skin, $skinFiles, $build, $link, $progress, $srow, $warnings);
                $items[] = $srow;
                if ($surl !== null) {
                    $entry['skins'][$skin] = ['url' => $surl];
                }
            }
            if (isset($entry['skins'])) {
                $entry['skins'] = (object) $entry['skins'];   // ids like "0" must stay JSON object keys
            }
            $content['cars'][$car] = $entry;
        }
        if (isset($content['cars'])) {
            $content['cars'] = (object) $content['cars'];
        }

        // Track
        if ($used['track'] !== '') {
            $progress('Checking track ' . $used['track']);
            $item = $s3->item('tracks', $used['track']);
            $row = ['kind' => 'track', 'id' => $used['track'], 'size' => array_sum(array_column($item['files'], 'size'))];
            $url = $this->resolve($packager, $item, 'tracks', $used['track'], null, $item['files'], $build, $link, $progress, $row, $warnings);
            $items[] = $row;
            if ($url !== null) {
                $content['track'] = ['url' => $url] + ($item['version'] !== '' ? ['version' => $item['version']] : []);
            }
        }

        // Weather: match GRAPHICS= values (which may carry CSP suffixes) against the bucket's weather folders
        $weatherLinks = [];
        $seen = [];
        if ($used['weather'] !== []) {
            $available = $s3->folders($prefix . 'weather/');
            usort($available, fn ($a, $b) => strlen($b) <=> strlen($a));
            foreach ($used['weather'] as $graphics) {
                $id = null;
                foreach ($available as $w) {
                    if (strcasecmp($graphics, $w) === 0 || stripos($graphics, $w . '_') === 0) {
                        $id = $w;
                        break;
                    }
                }
                $label = $id ?? (string) preg_replace('/_[a-z]+=.*$/i', '', $graphics);
                if (isset($seen[strtolower($label)])) {
                    continue;
                }
                $seen[strtolower($label)] = true;
                if ($id === null) {
                    $items[] = ['kind' => 'weather', 'id' => $label, 'status' => 'missing', 'size' => 0, 'message' => 'Not in the bucket'];

                    continue;
                }
                $progress('Checking weather ' . $id);
                $item = $s3->item('weather', $id);
                $row = ['kind' => 'weather', 'id' => $id, 'size' => array_sum(array_column($item['files'], 'size'))];
                $url = $this->resolve($packager, $item, 'weather', $id, null, $item['files'], $build, $link, $progress, $row, $warnings);
                $items[] = $row;
                if ($url !== null) {
                    $weatherLinks[$id] = $url;
                }
            }
        }

        $progress('Writing links to the server');
        $changed = $this->writeContentJson($wings, $content);
        try {
            $changed = $this->writeDescription($wings, $weatherLinks) || $changed;
        } catch (\Throwable $e) {
            $warnings[] = 'Weather links were not added to the server description: ' . $e->getMessage();
        }

        // Only these package keys may be served by the panel download route.
        $served = [];
        foreach ($items as $r) {
            if (! empty($r['key'])) {
                $served[] = $r['key'];
            }
        }
        $this->patchState(['served' => $served]);

        return ['items' => $items, 'changed' => $changed, 'warnings' => $warnings];
    }

    /** Fills $row (status, url, key, message) and returns the download URL, or null when there is none. */
    private function resolve(CmPackager $packager, array $item, string $kind, string $id, ?string $skin, array $files, bool $build, callable $link, callable $progress, array &$row, array &$warnings): ?string
    {
        if (! $item['found']) {
            $row += ['status' => 'missing', 'message' => 'Not in the bucket'];

            return null;
        }
        if ($item['archive'] !== null && $files === []) {
            $row['size'] = $item['archive']['size'];
            try {
                $key = $packager->ensureCopy($kind, $id, $item['archive']);
            } catch (\Throwable $e) {
                report($e);
                $warnings[] = $e->getMessage();
                $row += ['status' => 'error', 'message' => 'Copying the archive failed (' . class_basename($e) . ')'];

                return null;
            }
            $row += ['status' => 'prebuilt', 'url' => $link($key), 'key' => $key, 'message' => 'Archive from the bucket'];

            return $row['url'];
        }
        $key = $packager->key($kind, $id, S3Content::fingerprint($files), $skin);
        try {
            if (! $build && ! $packager->exists($key)) {
                $row += ['status' => 'pending', 'message' => 'Zip not built yet'];

                return null;
            }
            $key = $packager->ensure($kind, $id, $files, $skin, $progress);
        } catch (\Throwable $e) {
            report($e);
            $warnings[] = $e->getMessage();
            $row += ['status' => 'error', 'message' => $e instanceof \RuntimeException ? $e->getMessage() : 'Packaging failed (' . class_basename($e) . ')'];

            return null;
        }
        $row += ['status' => 'linked', 'url' => $link($key), 'key' => $key, 'message' => ''];

        return $row['url'];
    }

    /**
     * What the server uses, read straight from its config files (never writes).
     *
     * @return array{cars:array<string,list<string>>,track:string,weather:list<string>}
     */
    public static function used(WingsClient $wings): array
    {
        $ini = Ini::parse($wings->read(ServerConfig::SERVER) ?? '');
        $entries = EntryList::parse($wings->read(ServerConfig::ENTRIES) ?? '');
        $cars = [];
        foreach (array_merge(ServerConfig::normalizeCarList($ini['SERVER']['CARS'] ?? ''), EntryList::models($entries)) as $car) {
            if (S3Content::validId($car)) {
                $cars[$car] ??= [];
            }
        }
        foreach ($entries as $slot) {
            $car = trim((string) ($slot['MODEL'] ?? ''));
            $skin = trim((string) ($slot['SKIN'] ?? ''));
            if (isset($cars[$car]) && $skin !== '' && S3Content::validId($skin) && ! in_array($skin, $cars[$car], true)) {
                $cars[$car][] = $skin;
            }
        }
        $weather = [];
        foreach ($ini as $section => $pairs) {
            $g = trim((string) ($pairs['GRAPHICS'] ?? ''));
            if (preg_match('/^WEATHER_\d+$/i', (string) $section) && $g !== '' && S3Content::validId($g) && ! in_array($g, $weather, true)) {
                $weather[] = $g;
            }
        }
        $track = ServerConfig::cleanTrackName((string) ($ini['SERVER']['TRACK'] ?? ''));

        return ['cars' => $cars, 'track' => S3Content::validId($track) ? $track : '', 'weather' => $weather];
    }

    /** Writes content.json when it changed. A hand-made file is kept as content.json.bak first. */
    private function writeContentJson(WingsClient $wings, array $content): bool
    {
        $json = json_encode($content, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
        $old = $wings->read(self::CONTENT_JSON);
        if ($old !== null && trim($old) === trim($json)) {
            return false;
        }
        if ($old === null) {
            $wings->createDirectory('cfg', 'cm_content');
        } elseif (! str_contains($old, '"' . self::MARKER_KEY . '"') && trim($old) !== '') {
            $wings->write(self::CONTENT_JSON . '.bak', $old);
        }
        $wings->write(self::CONTENT_JSON, $json);

        return true;
    }

    /**
     * Keeps a plugin-managed block with the weather links at the end of ServerDescription in extra_cfg.yml.
     * The rest of the description and of the file is left as it is.
     *
     * @param  array<string,string>  $links  weather id => URL
     */
    private function writeDescription(WingsClient $wings, array $links): bool
    {
        $raw = $wings->read(ServerConfig::EXTRA);
        if ($raw === null) {
            return false;
        }
        $parsed = Yaml::parse($raw, Yaml::PARSE_CUSTOM_TAGS);
        $desc = is_array($parsed) && is_string($parsed['ServerDescription'] ?? null) ? $parsed['ServerDescription'] : '';
        $clean = trim((string) preg_replace('/\s*' . preg_quote(self::DESC_START, '/') . '.*?' . preg_quote(self::DESC_END, '/') . '/s', '', $desc));
        $block = '';
        if ($links) {
            $block = self::DESC_START . "\n";
            foreach ($links as $id => $url) {
                $block .= $id . ': ' . $url . "\n";
            }
            $block .= self::DESC_END;
        }
        $new = trim($clean . ($clean !== '' && $block !== '' ? "\n\n" : '') . $block);
        if ($new === trim($desc)) {
            return false;
        }

        // Drop the old top-level ServerDescription node (one line or an indented block), then add ours.
        $out = [];
        $skipping = false;
        $anchor = null;
        foreach (preg_split('/\r\n|\n|\r/', $raw) as $line) {
            if (preg_match('/^ServerDescription\s*:/', $line)) {
                $skipping = true;

                continue;
            }
            if ($skipping && ($line === '' || preg_match('/^[ \t]/', $line))) {
                continue;
            }
            $skipping = false;
            $out[] = $line;
            if ($anchor === null && preg_match('/^EnableServerDetails\s*:/', $line)) {
                $anchor = count($out);
            }
        }
        if ($new !== '') {
            $node = 'ServerDescription: ' . json_encode($new, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $anchor === null ? $out[] = $node : array_splice($out, $anchor, 0, [$node]);
        }
        $text = rtrim(implode("\n", $out)) . "\n";
        $check = Yaml::parse($text, Yaml::PARSE_CUSTOM_TAGS);
        if (! is_array($check) || (string) ($check['ServerDescription'] ?? '') !== $new) {
            throw new \RuntimeException('extra_cfg.yml could not be updated safely.');
        }
        $wings->write(ServerConfig::EXTRA . '.bak', $raw);
        $wings->write(ServerConfig::EXTRA, $text);

        return true;
    }
}
