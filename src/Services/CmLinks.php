<?php

namespace AcManager\Services;

use AcManager\Support\EntryList;
use AcManager\Support\Ini;
use App\Models\Server;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Yaml\Yaml;

/**
 * Content Manager download links for one server.
 *
 * Works out which cars, skins, track and weather the server uses, finds them in the content bucket and writes
 * cfg/cm_content/content.json with a panel download link for each. Nothing is zipped ahead of time: the link
 * streams the item as a zip straight from the bucket (CmDownloadController). AssettoServer only passes cars,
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

    /** Folder for writing (created when missing). Reads use path(), so unknown ids never create folders. */
    public function dir(): string
    {
        $dir = $this->path();
        @mkdir($dir, 0700, true);

        return $dir;
    }

    public function path(): string
    {
        return storage_path('app/ac-manager/' . $this->uuid . '/cm-links');
    }

    public function isEnabled(): bool
    {
        return is_file($this->path() . '/enabled');
    }

    /** The saved token, or '' when there is none yet. Never creates one. */
    public function savedToken(): string
    {
        $token = trim((string) @file_get_contents($this->path() . '/token'));

        return preg_match('/^[a-f0-9]{64}$/', $token) ? $token : '';
    }

    public function setEnabled(bool $on): void
    {
        $on ? @touch($this->dir() . '/enabled') : @unlink($this->dir() . '/enabled');
    }

    /** @return array<string, mixed> */
    public function state(): array
    {
        $data = @json_decode((string) @file_get_contents($this->path() . '/state.json'), true);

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

    /** Secret part of the panel download URLs. */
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

    /** Panel address of the download links. Not url(): that follows the address the admin happens to browse on. */
    public function proxyBase(bool $lan = false): string
    {
        return ($lan ? self::lanPanelUrl() : rtrim((string) config('app.url'), '/')) . '/ac-content/' . $this->uuid . '/' . $this->token();
    }

    /** This panel's address on the local network, or '' when LAN links are not set up. */
    public static function lanPanelUrl(): string
    {
        return rtrim(trim((string) config('assetto-corsa-manager.s3.lan_panel_url', '')), '/');
    }

    /** @return list<string> items ("cars/<id>", lower case) that were switched to the LAN download address */
    public function lanItems(): array
    {
        $data = @json_decode((string) @file_get_contents($this->path() . '/lan-items.json'), true);

        return is_array($data) ? array_values(array_filter($data, 'is_string')) : [];
    }

    public static function itemKey(string $kind, string $id): string
    {
        return mb_strtolower($kind . '/' . $id);
    }

    /**
     * Chooses the download address for items. A car's skins follow the car. Takes effect on the next run().
     *
     * @param  list<string>  $keys  from itemKey()
     */
    public function setLan(array $keys, bool $lan): void
    {
        Cache::lock('acm:lan-items:' . $this->uuid, 10)->block(5, function () use ($keys, $lan) {
            $now = $lan ? array_unique([...$this->lanItems(), ...$keys]) : array_diff($this->lanItems(), $keys);
            $file = $this->dir() . '/lan-items.json';
            $tmp = $file . '.' . getmypid() . '.tmp';
            file_put_contents($tmp, json_encode(array_values($now), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            rename($tmp, $file);
        });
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

    /** Download URL for an item: <base>/<kind>/<id>.zip, skins <base>/skins/<car>/<skin>.zip. */
    public static function urlFor(string $base, string $kind, string $id, ?string $skin = null, string $ext = 'zip'): string
    {
        $path = $skin === null ? $kind . '/' . rawurlencode($id) : 'skins/' . rawurlencode($id) . '/' . rawurlencode($skin);

        return rtrim($base, '/') . '/' . $path . '.' . $ext;
    }

    /** Key of an item in the "served" list (what the download route may hand out). */
    public static function servedKey(string $kind, string $id, ?string $skin = null): string
    {
        return $skin === null ? $kind . '/' . $id : 'skins/' . $id . '/' . $skin;
    }

    /**
     * Scans the bucket for what the server uses and writes the links to the server.
     *
     * @return array{items:list<array>,changed:bool,warnings:list<string>}
     */
    public function run(WingsClient $wings, S3Content $s3, ?callable $progress = null): array
    {
        $progress ??= fn (string $m) => null;
        $publicBase = $this->proxyBase();
        $lanBase = self::lanPanelUrl() !== '' ? $this->proxyBase(lan: true) : null;
        $lanItems = $lanBase !== null ? array_flip($this->lanItems()) : [];
        $used = self::used($wings);
        $prefix = $s3->prefix();
        $warnings = [];
        $items = [];
        $served = [];
        $content = [self::MARKER_KEY => self::MARKER];

        $link = function (array $item, string $kind, string $id, ?string $skin, array &$row) use ($publicBase, $lanBase, $lanItems, &$served): ?string {
            if (! $item['found']) {
                $row += ['status' => 'missing', 'message' => 'Not in the bucket'];

                return null;
            }
            $row['lan'] = isset($lanItems[self::itemKey($kind, $id)]);
            $base = $row['lan'] ? $lanBase : $publicBase;
            if ($item['files'] === [] && $item['archive'] !== null) {
                $row['size'] = $item['archive']['size'];
                $ext = strtolower(pathinfo($item['archive']['key'], PATHINFO_EXTENSION));
                $row += ['status' => 'archive', 'url' => self::urlFor($base, $kind, $id, $skin, $ext), 'message' => 'Archive from the bucket'];
            } else {
                $row += ['status' => 'linked', 'url' => self::urlFor($base, $kind, $id, $skin), 'message' => ''];
            }
            $served[] = self::servedKey($kind, $id, $skin);

            return $row['url'];
        };

        // Cars and their skins
        foreach ($used['cars'] as $car => $skins) {
            $progress('Checking car ' . $car);
            $item = $s3->item('cars', $car);
            $row = ['kind' => 'car', 'id' => $car, 'size' => array_sum(array_column($item['files'], 'size'))];
            $url = $link($item, 'cars', $car, null, $row);
            $items[] = $row;
            if ($url === null) {
                continue;
            }
            $entry = ['url' => $url];
            if ($item['version'] !== '') {
                $entry['version'] = $item['version'];
            }
            foreach ($skins as $skin) {
                $skinFiles = self::skinFiles($item['files'], $skin);
                $srow = ['kind' => 'skin', 'id' => $car . ' / ' . $skin, 'size' => array_sum(array_column($skinFiles, 'size'))];
                $surl = $link(['found' => $skinFiles !== [], 'files' => $skinFiles, 'archive' => null], 'cars', $car, $skin, $srow);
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
            $url = $link($item, 'tracks', $used['track'], null, $row);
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
                $url = $link($item, 'weather', $id, null, $row);
                $items[] = $row;
                if ($url !== null) {
                    $weatherLinks[$id] = $url;
                }
            }
        }

        // Saved before the links reach the server, so they work the moment the server publishes them.
        $this->patchState(['served' => array_values(array_unique($served))]);

        $progress('Writing links to the server');
        $changed = $this->writeContentJson($wings, $content);
        try {
            $changed = $this->writeDescription($wings, $weatherLinks) || $changed;
        } catch (\Throwable $e) {
            $warnings[] = 'Weather links were not added to the server description: ' . $e->getMessage();
        }

        return ['items' => $items, 'changed' => $changed, 'warnings' => $warnings];
    }

    /**
     * One skin's files out of a car's file list, with paths relative to the skin folder.
     *
     * @param  list<array{key:string,size:int,etag:string,rel:string}>  $carFiles
     * @return list<array{key:string,size:int,etag:string,rel:string}>
     */
    public static function skinFiles(array $carFiles, string $skin): array
    {
        $out = [];
        $start = 'skins/' . $skin . '/';
        foreach ($carFiles as $f) {
            if (str_starts_with($f['rel'], $start)) {
                $out[] = ['rel' => substr($f['rel'], strlen($start))] + $f;
            }
        }

        return $out;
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
