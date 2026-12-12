<?php

namespace AcManager\Http;

use AcManager\Services\Catalog;
use AcManager\Services\CmLinks;
use AcManager\Services\ContentJobs;
use AcManager\Services\ModCatalog;
use AcManager\Services\ModInstaller;
use AcManager\Services\PanelCache;
use AcManager\Services\ServerConfig;
use AcManager\Services\WingsClient;
use AcManager\Support\Access;
use AcManager\Support\EntryList;
use AcManager\Support\Fs;
use AcManager\Support\JobStore;
use App\Models\Server;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;

class AcController extends Controller
{
    private const READ = ['file.read-content'];

    private const WRITE = ['file.create', 'file.update'];

    /** 4 MB chunks: 25,000 of them covers a 100 GB file. */
    private const MAX_CHUNKS = 25000;

    private const MAX_FOLDER_FILES = 200000;

    private const ARCHIVE_PATTERN = '/\.(zip|7z|rar|tar|tar\.gz|tgz)$/i';

    private function server(Request $request, string $uuid, array $permissions): Server
    {
        $server = Server::query()->where('uuid', $uuid)->first();
        abort_unless($server && Access::isAcServer($server), 404);
        // Same rule as the pages: nothing while the server is suspended, installing, transferring or restoring.
        abort_if($server->isInConflictState(), 409, 'This server is not available right now (suspended, installing or being transferred).');
        abort_unless(Access::allows($server, $request->user(), $permissions), 403);

        return $server;
    }

    private function jobs(Server $server): JobStore
    {
        return ContentJobs::for($server)->store();
    }

    private function fail(\Throwable $e, int $status = 422): JsonResponse
    {
        report($e);
        $message = $e instanceof \InvalidArgumentException || $e instanceof \RuntimeException
            ? $e->getMessage()
            : 'The game server node did not accept the request (' . class_basename($e) . ').';

        return response()->json(['message' => $message], $status);
    }

    private function forgetCatalog(Server $server): void
    {
        Catalog::forget($server);
    }

    public function catalog(Request $request, string $uuid): JsonResponse
    {
        $server = $this->server($request, $uuid, self::READ);
        try {
            return response()->json(Catalog::get($server, $request->boolean('refresh')));
        } catch (\Throwable $e) {
            return $this->fail($e, 502);
        }
    }

    /** Serves preview images from panel disk cache when opted in, or directly from Wings when caching is disabled. */
    public function file(Request $request, string $uuid)
    {
        $server = $this->server($request, $uuid, self::READ);
        $path = (string) $request->query('path', '');
        abort_unless(preg_match('#^content/(cars|tracks|weather)/[^?]+\.(png|jpe?g|webp)$#i', $path) && ! str_contains($path, '..'), 404);

        $cache = PanelCache::forServer($server);
        $caching = $cache->isEnabled();
        $type = match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => 'image/jpeg',
        };

        // When caching is opted in:
        if ($caching) {
            // 1. Serve directly from panel host disk cache if available
            if ($cache->hasThumb($path)) {
                return response()->file($cache->thumbPath($path), [
                    'Content-Type' => $type,
                    'Cache-Control' => 'public, max-age=604800, stale-while-revalidate=2592000',
                ]);
            }

            // 2. Return 404 immediately if known missing, preventing Wings 404 spam
            if ($cache->is404($path)) {
                abort(404);
            }
        }

        // Fetch from Wings
        try {
            $data = WingsClient::forServer($server)->read($path, 6_000_000);
        } catch (\Throwable) {
            $data = null;
        }

        if ($data === null || $data === '') {
            if ($caching) {
                $cache->mark404($path);
            }
            abort(404);
        }

        // If caching is opted in, save to panel disk
        if ($caching) {
            $localPath = $cache->saveThumb($path, $data);

            return response()->file($localPath, [
                'Content-Type' => $type,
                'Cache-Control' => 'public, max-age=604800, stale-while-revalidate=2592000',
            ]);
        }

        // If caching is OFF, return stream directly without saving to panel disk
        return response($data, 200, ['Content-Type' => $type, 'Cache-Control' => 'private, max-age=3600']);
    }

    public function configShow(Request $request, string $uuid): JsonResponse
    {
        $server = $this->server($request, $uuid, self::READ);
        try {
            return response()->json((new ServerConfig(WingsClient::forServer($server), $server))->read());
        } catch (\Throwable $e) {
            return $this->fail($e, 502);
        }
    }

    public function configSave(Request $request, string $uuid): JsonResponse
    {
        $server = $this->server($request, $uuid, self::WRITE);
        try {
            $payload = $request->json()->all();
            $warnings = (new ServerConfig(WingsClient::forServer($server), $server))->save($payload);

            // Update used cars in cache for all cars configured on this server
            $usedCars = [];
            if (isset($payload['server']['SERVER']['CARS'])) {
                $usedCars = ServerConfig::normalizeCarList($payload['server']['SERVER']['CARS']);
            }
            if (isset($payload['entries']) && is_array($payload['entries'])) {
                $usedCars = array_values(array_unique(array_merge($usedCars, EntryList::models($payload['entries']))));
            }
            if (! empty($usedCars)) {
                PanelCache::forServer($server)->updateUsedCars($usedCars);
            }
            CmLinks::queue($server);
        } catch (\Throwable $e) {
            return $this->fail($e);
        }

        return response()->json(['ok' => true, 'warnings' => $warnings]);
    }

    public function modDelete(Request $request, string $uuid): JsonResponse
    {
        $server = $this->server($request, $uuid, [...self::WRITE, 'file.delete']);
        $kind = (string) $request->input('kind');
        $name = (string) $request->input('name');
        $car = (string) $request->input('car');
        abort_unless(in_array($kind, ['car', 'track', 'skin', 'weather'], true), 422);
        abort_unless($name !== '' && Fs::safeName($name) === $name && ($kind !== 'skin' || ($car !== '' && Fs::safeName($car) === $car)), 422);

        $root = match ($kind) {
            'car' => 'content/cars',
            'track' => 'content/tracks',
            'weather' => 'content/weather',
            'skin' => "content/cars/$car/skins",
        };
        try {
            WingsClient::forServer($server)->delete($root, [$name]);
        } catch (\Throwable $e) {
            return $this->fail($e, 502);
        }

        $cache = PanelCache::forServer($server);
        if ($kind === 'car') {
            $cache->deleteCar($name);
        } elseif ($kind === 'track') {
            $cache->deleteTrack($name);
        } elseif ($kind === 'skin') {
            $cache->deleteSkin($car, $name);
        } elseif ($kind === 'weather') {
            $cache->deleteWeather($name);
        }
        $this->forgetCatalog($server);

        return response()->json(['ok' => true]);
    }

    public function cacheToggle(Request $request, string $uuid): JsonResponse
    {
        $server = $this->server($request, $uuid, self::WRITE);
        $enabled = $request->boolean('enabled');
        $cache = PanelCache::forServer($server);
        $cache->setEnabled($enabled);

        if (! $enabled && $request->boolean('clear', true)) {
            $cache->clearAll();
            Cache::forget('acm:catalog:' . $server->uuid);
        }

        return response()->json([
            'ok' => true,
            'enabled' => $enabled,
        ]);
    }

    public function cacheSync(Request $request, string $uuid): JsonResponse
    {
        $server = $this->server($request, $uuid, self::READ);
        $cache = PanelCache::forServer($server);
        if (! $cache->isEnabled()) {
            return response()->json(['message' => 'Panel caching is currently disabled. Opt in by enabling caching first.'], 400);
        }

        try {
            $wings = WingsClient::forServer($server);

            if ($request->boolean('rescan') || ! $cache->hasCatalog()) {
                $catalog = (new ModCatalog($wings))->build();
                try {
                    $catalog['usedCars'] = EntryList::models(EntryList::parse($wings->read(ServerConfig::ENTRIES) ?? ''));
                } catch (\Throwable) {
                    $catalog['usedCars'] = [];
                }
                $cache->saveCatalog($catalog);
            } else {
                $catalog = $cache->getCatalog() ?? ['cars' => [], 'tracks' => []];
            }

            $all = $request->boolean('all');
            $paths = $all
                ? PanelCache::collectAllThumbnailPaths($catalog)
                : PanelCache::collectPrimaryThumbnailPaths($catalog);

            $saved = $cache->warmup($wings, $paths);

            return response()->json([
                'ok' => true,
                'saved' => $saved,
                'total' => count($paths),
            ]);
        } catch (\Throwable $e) {
            return $this->fail($e, 502);
        }
    }

    public function cacheClear(Request $request, string $uuid): JsonResponse
    {
        $server = $this->server($request, $uuid, self::WRITE);
        $cache = PanelCache::forServer($server);
        $cache->clearAll();
        Cache::forget('acm:catalog:' . $server->uuid);

        return response()->json(['ok' => true]);
    }

    public function uploadChunk(Request $request, string $uuid): JsonResponse
    {
        $server = $this->server($request, $uuid, self::WRITE);
        $upload = (string) $request->query('upload');
        $index = (int) $request->query('index');
        $total = (int) $request->query('total');
        $name = (string) $request->query('name');
        abort_unless(preg_match('/^[A-Za-z0-9-]{8,64}$/', $upload) && $total >= 1 && $total <= self::MAX_CHUNKS && preg_match(self::ARCHIVE_PATTERN, $name), 422);

        $dir = ContentJobs::for($server)->uploadsDir();
        if ($index === 0) {
            ContentJobs::for($server)->cleanup();
        }
        $part = "$dir/$upload.part";
        $have = is_file($part) ? (int) filesize($part) : 0;
        $meta = "$dir/$upload.meta";

        if ($index === 0) {
            @unlink($part);
            file_put_contents($meta, '0');
        } elseif ((int) @file_get_contents($meta) !== $index) {
            return response()->json(['message' => 'Upload chunks arrived out of order. Try again.'], 409);
        }
        $body = $request->getContent();
        if ($have + strlen($body) > ModInstaller::maxBytes()) {
            @unlink($part);

            return response()->json(['message' => 'The archive is larger than ' . ModInstaller::maxLabel() . '.'], 413);
        }
        file_put_contents($part, $body, FILE_APPEND | LOCK_EX);
        file_put_contents($meta, (string) ($index + 1));

        return response()->json(['ok' => true]);
    }

    public function uploadFinish(Request $request, string $uuid): JsonResponse
    {
        $server = $this->server($request, $uuid, self::WRITE);
        $upload = (string) $request->input('upload');
        $name = basename((string) $request->input('name'));
        $total = (int) $request->input('total');
        abort_unless(preg_match('/^[A-Za-z0-9-]{8,64}$/', $upload) && preg_match(self::ARCHIVE_PATTERN, $name), 422);

        $dir = ContentJobs::for($server)->uploadsDir();
        if ((int) @file_get_contents("$dir/$upload.meta") !== $total || ! is_file("$dir/$upload.part")) {
            return response()->json(['message' => 'The upload is incomplete.'], 409);
        }

        $jobs = $this->jobs($server);
        $ext = preg_match('/\.tar\.gz$/i', $name) ? 'tar.gz' : strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $id = $jobs->create(['phase' => 'queued', 'message' => 'Waiting to unpack', 'name' => $name, 'archive' => "upload.$ext"]);
        rename("$dir/$upload.part", $jobs->dir($id) . "/upload.$ext");
        @unlink("$dir/$upload.meta");

        ContentJobs::for($server)->spawn($id, 'prepare');

        return response()->json(['job' => $id]);
    }

    /** Folder upload, step 1: open a job whose files are written straight into its extracted/ folder. */
    public function folderStart(Request $request, string $uuid): JsonResponse
    {
        $server = $this->server($request, $uuid, self::WRITE);
        $name = Fs::safeName(basename((string) $request->input('name', 'folder'))) ?: 'folder';
        $files = (int) $request->input('files');
        $bytes = (int) $request->input('bytes');
        abort_unless($files >= 1 && $files <= self::MAX_FOLDER_FILES, 422, 'Too many files in one folder upload.');
        if ($bytes > ModInstaller::maxBytes()) {
            return response()->json(['message' => 'This folder is larger than ' . ModInstaller::maxLabel() . '.'], 413);
        }

        $jobsSvc = ContentJobs::for($server);
        $jobsSvc->cleanup();
        $free = @disk_free_space($jobsSvc->base());
        $need = (int) ($bytes * 1.5) + 2 * 1024 ** 3;
        if ($free !== false && $free < $need) {
            return response()->json(['message' => 'Not enough free disk space on the panel host for this folder: about ' . ModInstaller::human($need) . ' is needed, ' . ModInstaller::human((int) $free) . ' is free.'], 507);
        }

        $jobs = $jobsSvc->store();
        $id = $jobs->create(['phase' => 'receiving', 'message' => 'Receiving files', 'name' => $name, 'source' => 'folder', 'received' => 0]);
        @mkdir($jobs->dir($id) . '/extracted', 0700, true);

        return response()->json(['job' => $id]);
    }

    /** Folder upload, step 2: one chunk of one file. Chunks of a file arrive in order; files may arrive in parallel. */
    public function folderFile(Request $request, string $uuid): JsonResponse
    {
        $server = $this->server($request, $uuid, self::WRITE);
        $jobId = (string) $request->query('job');
        $index = (int) $request->query('index');
        $total = (int) $request->query('total');
        $path = self::cleanRelativePath((string) $request->query('path'));
        abort_unless($path !== null && $index >= 0 && $total >= 1 && $index < $total && $total <= self::MAX_CHUNKS, 422, 'Bad file path.');

        $jobs = ContentJobs::for($server)->store();
        try {
            $job = $jobs->get($jobId);
        } catch (\InvalidArgumentException) {
            $job = null;
        }
        abort_unless($job && ($job['source'] ?? '') === 'folder' && ($job['phase'] ?? '') === 'receiving', 409, 'This upload is no longer receiving files.');

        $root = $jobs->dir($jobId) . '/extracted';
        $target = $root . '/' . $path;
        $meta = $jobs->dir($jobId) . '/.chunks-' . md5($path);
        @mkdir(dirname($target), 0700, true);
        if (is_link($target) || (file_exists($target) && ! is_file($target))) {
            abort(422, 'Bad file path.');
        }

        if ($index === 0) {
            @unlink($target);
            file_put_contents($meta, '0');
        } elseif ((int) @file_get_contents($meta) !== $index) {
            return response()->json(['message' => 'Upload chunks arrived out of order. Try again.'], 409);
        }

        $body = $request->getContent();
        if (! self::countFolderBytes($jobs->dir($jobId), strlen($body))) {
            return response()->json(['message' => 'This folder is larger than ' . ModInstaller::maxLabel() . '.'], 413);
        }
        file_put_contents($target, $body, FILE_APPEND | LOCK_EX);
        if ($index + 1 >= $total) {
            @unlink($meta);
        } else {
            file_put_contents($meta, (string) ($index + 1));
        }

        return response()->json(['ok' => true]);
    }

    /** Folder upload, step 3: all files are in, work out what they are. */
    public function folderFinish(Request $request, string $uuid): JsonResponse
    {
        $server = $this->server($request, $uuid, self::WRITE);
        $jobId = (string) $request->input('job');
        $jobsSvc = ContentJobs::for($server);
        $jobs = $jobsSvc->store();
        try {
            $job = $jobs->get($jobId);
        } catch (\InvalidArgumentException) {
            $job = null;
        }
        abort_unless($job && ($job['source'] ?? '') === 'folder' && ($job['phase'] ?? '') === 'receiving', 409);
        if (glob($jobs->dir($jobId) . '/.chunks-*')) {
            return response()->json(['message' => 'Some files did not finish uploading. Try again.'], 409);
        }

        $jobs->patch($jobId, ['phase' => 'queued', 'message' => 'Waiting to scan']);
        $jobsSvc->spawn($jobId, 'prepare');

        return response()->json(['job' => $jobId]);
    }

    /** Running total of bytes received for one folder upload; false once it would pass the upload limit. */
    private static function countFolderBytes(string $jobDir, int $add): bool
    {
        $fh = fopen($jobDir . '/.received-bytes', 'c+');
        if ($fh === false) {
            return false;
        }
        try {
            flock($fh, LOCK_EX);
            $have = (int) stream_get_contents($fh);
            if ($have + $add > ModInstaller::maxBytes()) {
                return false;
            }
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, (string) ($have + $add));

            return true;
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    /** Relative path inside an upload: forward slashes, no empty, dot or dot-dot segments, safe characters only. */
    public static function cleanRelativePath(string $path): ?string
    {
        $path = str_replace('\\', '/', $path);
        if ($path === '' || str_starts_with($path, '/') || strlen($path) > 1024) {
            return null;
        }
        $parts = explode('/', $path);
        if (count($parts) > 32) {
            return null;
        }
        foreach ($parts as $part) {
            if ($part === '' || $part === '.' || $part === '..' || ! preg_match('/^[^\x00-\x1f<>:"|?*]{1,200}$/u', $part)) {
                return null;
            }
        }

        return implode('/', $parts);
    }

    public function jobShow(Request $request, string $uuid, string $job): JsonResponse
    {
        $server = $this->server($request, $uuid, self::WRITE);
        $data = $this->jobs($server)->get($job);
        abort_unless($data, 404);

        return response()->json(array_intersect_key($data, array_flip(['phase', 'message', 'plan', 'progress', 'name'])));
    }

    public function jobInstall(Request $request, string $uuid, string $job): JsonResponse
    {
        $server = $this->server($request, $uuid, self::WRITE);
        $choices = collect($request->input('items', []))->keyBy('id')->all();
        try {
            ContentJobs::for($server)->confirm($job, $choices);
        } catch (\InvalidArgumentException | \RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(['ok' => true]);
    }

    public function jobCancel(Request $request, string $uuid, string $job): JsonResponse
    {
        $server = $this->server($request, $uuid, self::WRITE);
        $this->jobs($server)->delete($job);

        return response()->json(['ok' => true]);
    }

    public function restart(Request $request, string $uuid): JsonResponse
    {
        $server = $this->server($request, $uuid, ['control.restart']);
        try {
            WingsClient::forServer($server)->power('restart');
        } catch (\Throwable $e) {
            return $this->fail($e, 502);
        }

        return response()->json(['ok' => true]);
    }
}
