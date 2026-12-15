<?php

namespace AcManager\Services;

use Aws\Exception\AwsException;
use Aws\S3\Exception\S3Exception;
use Aws\S3\MultipartUploader;
use Aws\S3\S3Client;

/**
 * Access to the AC content bucket, used as it is (loose content/cars/<id>/... folders). Downloads only read;
 * mod installs also upload the full item here (the game server only gets the slim set, see ServerSlim).
 * Settings come from config('assetto-corsa-manager.s3'), see config/assetto-corsa-manager.php.
 * An admin only enters the endpoint, bucket and key; detect() works out the rest.
 */
final class S3Content
{
    public const KINDS = ['cars', 'tracks', 'weather'];

    /** Archives already in the bucket next to a folder (cars/<id>.zip) are linked as they are. */
    public const ARCHIVE_EXT = ['zip', '7z', 'rar'];

    private ?S3Client $client = null;

    private ?string $prefix = null;

    public function __construct(private array $cfg) {}

    public static function fromConfig(): self
    {
        $cfg = (array) config('assetto-corsa-manager.s3', []);
        $cfg['endpoint'] = self::activeEndpoint($cfg);

        return new self($cfg);
    }

    /** The storage address in use: the local network one when that is switched on, else the normal one. */
    public static function activeEndpoint(array $cfg): string
    {
        $lan = trim((string) ($cfg['lan_endpoint'] ?? ''));

        return ! empty($cfg['use_lan']) && $lan !== '' ? $lan : trim((string) ($cfg['endpoint'] ?? ''));
    }

    public function configured(): bool
    {
        return $this->bucket() !== '' && $this->hasCredentials();
    }

    public function hasCredentials(): bool
    {
        return (string) ($this->cfg['key'] ?? '') !== '' && (string) ($this->cfg['secret'] ?? '') !== '';
    }

    public function bucket(): string
    {
        return trim((string) ($this->cfg['bucket'] ?? ''));
    }

    public function client(): S3Client
    {
        if ($this->client === null) {
            if (! $this->hasCredentials()) {
                throw new \RuntimeException('Content storage is not set up. An admin can log in with the storage account on the plugin settings page.');
            }
            $config = [
                'version' => 'latest',
                'region' => (string) ($this->cfg['region'] ?? '') ?: 'us-east-1',
                'credentials' => ['key' => (string) $this->cfg['key'], 'secret' => (string) $this->cfg['secret']],
                'use_path_style_endpoint' => (bool) ($this->cfg['path_style'] ?? true),
                'http' => ['connect_timeout' => 10, 'timeout' => 0],
            ];
            $endpoint = trim((string) ($this->cfg['endpoint'] ?? ''));
            if ($endpoint !== '') {
                $config['endpoint'] = $endpoint;
            }
            if (isset($this->cfg['http_handler']) && is_callable($this->cfg['http_handler'])) {
                // tests only: a Guzzle-style fake network
                $config['http_handler'] = new \Aws\Handler\Guzzle\GuzzleHandler(new \GuzzleHttp\Client(['handler' => \GuzzleHttp\HandlerStack::create($this->cfg['http_handler'])]));
            }
            $this->client = new S3Client($config);
        }

        return $this->client;
    }

    /**
     * Folder that holds cars/, tracks/ and weather/: the saved one (filled in by detect()), else found by
     * looking at the bucket root, a content/ folder, and one folder deeper (e.g. "assetto-corsa/content/").
     */
    public function prefix(): string
    {
        if ($this->prefix !== null) {
            return $this->prefix;
        }
        $set = trim((string) ($this->cfg['prefix'] ?? ''));
        if ($set !== '' && $set !== '/') {
            return $this->prefix = self::folder($set);
        }
        $found = $this->findContent('', 2);
        if ($found === null) {
            throw new \RuntimeException('No cars/, tracks/ or weather/ folder was found in bucket "' . $this->bucket() . '" (also looked in content/ and one folder deeper). Upload your Assetto Corsa content folder to the bucket.');
        }

        return $this->prefix = $found;
    }

    private function findContent(string $at, int $depth): ?string
    {
        $here = $this->folders($at);
        $lower = array_map('strtolower', $here);
        foreach ($here as $i => $name) {
            if ($lower[$i] === 'content' && array_intersect(self::KINDS, $this->folders($at . $name . '/'))) {
                return $at . $name . '/';
            }
        }
        if (array_intersect(self::KINDS, $here)) {
            return $at;
        }
        if ($depth > 1) {
            foreach (array_slice($here, 0, 50) as $name) {
                if (($p = $this->findContent($at . $name . '/', $depth - 1)) !== null) {
                    return $p;
                }
            }
        }

        return null;
    }

    /** @return list<string> folder names directly below $prefix */
    public function folders(string $prefix): array
    {
        $out = [];
        $token = null;
        do {
            $args = ['Bucket' => $this->bucket(), 'Prefix' => $prefix, 'Delimiter' => '/', 'MaxKeys' => 1000];
            if ($token) {
                $args['ContinuationToken'] = $token;
            }
            $r = $this->client()->listObjectsV2($args);
            foreach ((array) ($r['CommonPrefixes'] ?? []) as $cp) {
                $name = substr((string) $cp['Prefix'], strlen($prefix), -1);
                if (self::validId($name)) {
                    $out[] = $name;
                }
            }
            $token = ! empty($r['IsTruncated']) ? ($r['NextContinuationToken'] ?? null) : null;
        } while ($token);

        return $out;
    }

    /** @return list<array{key:string,size:int,etag:string}> every object whose key starts with $prefix */
    public function objects(string $prefix, int $limit = 200000): array
    {
        $out = [];
        $token = null;
        do {
            $args = ['Bucket' => $this->bucket(), 'Prefix' => $prefix, 'MaxKeys' => 1000];
            if ($token) {
                $args['ContinuationToken'] = $token;
            }
            $r = $this->client()->listObjectsV2($args);
            foreach ((array) ($r['Contents'] ?? []) as $o) {
                $out[] = ['key' => (string) $o['Key'], 'size' => (int) $o['Size'], 'etag' => trim((string) ($o['ETag'] ?? ''), '"')];
            }
            if (count($out) > $limit) {
                throw new \RuntimeException('Too many files under ' . $prefix);
            }
            $token = ! empty($r['IsTruncated']) ? ($r['NextContinuationToken'] ?? null) : null;
        } while ($token);

        return $out;
    }

    /**
     * Everything the bucket has for one car, track or weather.
     *
     * @return array{found:bool,files:list<array{key:string,size:int,etag:string,rel:string}>,archive:?array{key:string,size:int,etag:string},version:string}
     */
    public function item(string $kind, string $id, bool $withVersion = true): array
    {
        if (! in_array($kind, self::KINDS, true) || ! self::validId($id)) {
            throw new \InvalidArgumentException('Invalid item.');
        }
        $base = $this->prefix() . $kind . '/' . $id;
        $files = [];
        $archive = null;
        // List the folder itself ("cars/ks/"), not "cars/ks", which would also walk every "cars/ks_*" item.
        foreach ($this->objects($base . '/') as $o) {
            $rel = substr($o['key'], strlen($base) + 1);
            if ($rel !== '' && ! str_ends_with($rel, '/') && self::safeRelative($rel)) {
                $files[] = $o + ['rel' => $rel];
            }
        }
        // An archive next to the folder: "cars/<id>.zip" (only keys starting with "<id>." are listed).
        foreach ($this->objects($base . '.', 1000) as $o) {
            if (preg_match('/^\.(' . implode('|', self::ARCHIVE_EXT) . ')$/i', substr($o['key'], strlen($base)))) {
                $archive = $o;
                break;
            }
        }
        usort($files, fn ($a, $b) => strcmp($a['rel'], $b['rel']));

        return ['found' => $files !== [] || $archive !== null, 'files' => $files, 'archive' => $archive, 'version' => $kind === 'weather' || ! $withVersion ? '' : $this->version($kind, $files)];
    }

    /**
     * Turns what an admin may paste ("s3.example.com", "https://s3.example.com/my-bucket/") into an endpoint
     * URL and, when the address carries one, a bucket name.
     *
     * @return array{0:string,1:string} endpoint, bucket from the path ('' when none)
     */
    public static function normalizeEndpoint(string $address): array
    {
        $address = trim($address);
        if ($address === '') {
            return ['', ''];
        }
        if (! preg_match('#^https?://#i', $address)) {
            $address = 'https://' . $address;
        }
        $parts = parse_url($address);
        if (! is_array($parts) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            throw new \InvalidArgumentException('The endpoint is not a valid web address.');
        }
        $host = str_contains($parts['host'], ':') && ! str_starts_with($parts['host'], '[') ? '[' . $parts['host'] . ']' : $parts['host'];
        $bucket = explode('/', trim((string) ($parts['path'] ?? ''), '/'))[0];

        return [strtolower($parts['scheme']) . '://' . strtolower($host) . (isset($parts['port']) ? ':' . $parts['port'] : ''), $bucket];
    }

    /**
     * Checks the endpoint, bucket and key, and works out everything else: region, URL style and the folder
     * that holds cars/, tracks/ and weather/. Nothing is saved here.
     *
     * @return array{endpoint:string,bucket:string,key:string,secret:string,region:string,path_style:bool,prefix:string}
     */
    public static function detect(string $endpoint, string $bucket, string $key, string $secret, ?callable $httpHandler = null): array
    {
        [$endpoint, $fromPath] = self::normalizeEndpoint($endpoint);
        $bucket = trim($bucket) !== '' ? trim($bucket) : $fromPath;
        if ($bucket === '') {
            throw new \InvalidArgumentException('Fill in the bucket that holds your Assetto Corsa content.');
        }
        if (trim($key) === '' || trim($secret) === '') {
            throw new \InvalidArgumentException('Fill in the access key and secret key (a storage username and password also work).');
        }
        $base = ['endpoint' => $endpoint, 'bucket' => $bucket, 'key' => trim($key), 'secret' => trim($secret)]
            + ($httpHandler ? ['http_handler' => $httpHandler] : []);
        $where = $endpoint !== '' ? $endpoint : 'AWS S3';

        $found = null;
        $firstError = null;   // the first URL style's error is the one worth showing
        $notFound = false;
        // Path-style (https://host/bucket) is what RustFS, MinIO and most self-hosted storage use; try it first.
        foreach ($endpoint !== '' ? [true, false] : [false, true] as $pathStyle) {
            $region = 'us-east-1';
            for ($attempt = 0; $attempt < 2; $attempt++) {
                $s3 = new self($base + ['region' => $region, 'path_style' => $pathStyle]);
                try {
                    $head = $s3->client()->headBucket(['Bucket' => $bucket, '@http' => ['connect_timeout' => 5, 'timeout' => 15]]);
                    $region = self::regionFrom((array) ($head['@metadata']['headers'] ?? [])) ?? $s3->locationOr($region);
                    $found = ['region' => $region, 'path_style' => $pathStyle];
                    break 2;
                } catch (S3Exception $e) {
                    $firstError ??= $e;
                    $notFound = $notFound || $e->getStatusCode() === 404;
                    $hinted = self::regionFrom((array) ($e->getResponse()?->getHeaders() ?? []));
                    if ($hinted !== null && $hinted !== $region) {
                        $region = $hinted;   // AWS tells us the right region; ask again there

                        continue;
                    }
                    if (in_array($e->getStatusCode(), [401, 403], true)) {
                        throw new \RuntimeException('The storage at ' . $where . ' refused the key: the access key or secret is wrong, or this key may not read bucket "' . $bucket . '".');
                    }
                    break;   // e.g. 404 here; the other URL style may still work
                } catch (\Throwable $e) {
                    $firstError ??= $e;
                    break;
                }
            }
        }
        if ($found === null) {
            if ($notFound) {
                throw new \RuntimeException('Bucket "' . $bucket . '" was not found at ' . $where . '.');
            }
            throw new \RuntimeException('Could not reach the storage at ' . $where . ' (' . self::short($firstError) . '). Check the endpoint address.');
        }

        $s3 = new self($base + $found);

        return ['endpoint' => $endpoint, 'bucket' => $bucket, 'key' => trim($key), 'secret' => trim($secret), 'region' => $found['region'], 'path_style' => $found['path_style'], 'prefix' => $s3->prefix()];
    }

    private static function regionFrom(array $headers): ?string
    {
        foreach ($headers as $name => $value) {
            if (strtolower((string) $name) === 'x-amz-bucket-region') {
                $value = trim((string) (is_array($value) ? ($value[0] ?? '') : $value));

                return preg_match('/^[a-z0-9-]{2,40}$/i', $value) ? $value : null;
            }
        }

        return null;
    }

    /** GetBucketLocation as a second source for the region; self-hosted storage often has none. */
    private function locationOr(string $fallback): string
    {
        try {
            $loc = trim((string) ($this->client()->getBucketLocation(['Bucket' => $this->bucket()])['LocationConstraint'] ?? ''));

            return preg_match('/^[a-z0-9-]{2,40}$/i', $loc) ? $loc : $fallback;
        } catch (\Throwable) {
            return $fallback;
        }
    }

    private static function short(?\Throwable $e): string
    {
        if ($e === null) {
            return 'no answer';
        }
        $msg = $e instanceof AwsException ? ($e->getAwsErrorMessage() ?: $e->getAwsErrorCode() ?: '') : '';
        if ($msg === '') {
            $msg = $e->getPrevious()?->getMessage() ?: $e->getMessage();
        }

        return mb_substr(trim(preg_replace('/\s+/', ' ', (string) $msg)), 0, 160);
    }

    /** Bucket folder of an item: <prefix>cars/<id>/, or <prefix>cars/<car>/skins/<skin>/ for a skin. */
    public function itemPrefix(string $kind, string $id, ?string $car = null): string
    {
        $folder = match ($kind) {
            'car' => 'cars', 'track' => 'tracks', 'weather' => 'weather', 'skin' => 'skin', default => '',
        };
        if ($folder === '' || ! self::validId($id) || ($kind === 'skin' && ($car === null || ! self::validId($car)))) {
            throw new \InvalidArgumentException('Invalid item.');
        }

        return $this->prefix() . ($kind === 'skin' ? 'cars/' . $car . '/skins/' . $id : $folder . '/' . $id) . '/';
    }

    /** Puts and removes a tiny object, so a read-only key is noticed at setup. */
    public function canWrite(): bool
    {
        $key = $this->prefix() . '.acm-write-check-' . bin2hex(random_bytes(4));
        try {
            $this->client()->putObject(['Bucket' => $this->bucket(), 'Key' => $key, 'Body' => 'ok']);
            $this->client()->deleteObject(['Bucket' => $this->bucket(), 'Key' => $key]);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Uploads every file below $dir to $keyPrefix (which ends in "/"), checking each upload.
     *
     * @param  callable(int,int):void|null  $progress  bytes done, bytes total
     * @return int bytes uploaded
     */
    public function uploadDir(string $dir, string $keyPrefix, ?callable $progress = null): int
    {
        $files = [];
        $total = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $f) {
            if ($f->isFile() && ! $f->isLink()) {
                $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($dir) + 1));
                if (self::safeRelative($rel)) {
                    $files[] = [$f->getPathname(), $rel, (int) $f->getSize()];
                    $total += (int) $f->getSize();
                }
            }
        }
        $done = 0;
        foreach ($files as [$path, $rel, $size]) {
            $key = $keyPrefix . $rel;
            if ($size < 256 * 1024 * 1024) {
                $md5 = md5_file($path);
                $fh = fopen($path, 'rb');
                try {
                    $this->client()->putObject(['Bucket' => $this->bucket(), 'Key' => $key, 'Body' => $fh, 'ContentLength' => $size, 'ContentMD5' => base64_encode(hex2bin($md5))]);
                } finally {
                    is_resource($fh) && fclose($fh);
                }
            } else {
                (new MultipartUploader($this->client(), $path, ['bucket' => $this->bucket(), 'key' => $key, 'part_size' => 64 * 1024 * 1024]))->upload();
            }
            $head = $this->client()->headObject(['Bucket' => $this->bucket(), 'Key' => $key]);
            if ((int) $head['ContentLength'] !== $size) {
                throw new \RuntimeException('The bucket did not store ' . $rel . ' correctly.');
            }
            $done += $size;
            $progress && $progress($done, $total);
        }

        return $done;
    }

    /** Deletes every object below $keyPrefix (which must be an item folder, see itemPrefix()). */
    public function deletePrefix(string $keyPrefix): void
    {
        if (! str_ends_with($keyPrefix, '/') || substr_count(trim(substr($keyPrefix, strlen($this->prefix())), '/'), '/') < 1) {
            throw new \InvalidArgumentException('Refusing to delete outside an item folder.');
        }
        $keys = array_map(fn ($o) => ['Key' => $o['key']], $this->objects($keyPrefix));
        foreach (array_chunk($keys, 500) as $chunk) {
            $this->client()->deleteObjects(['Bucket' => $this->bucket(), 'Delete' => ['Objects' => $chunk]]);
        }
    }

    /** AC folder names: letters, digits, spaces and a few symbols; never path tricks. */
    public static function validId(string $id): bool
    {
        return $id !== '' && strlen($id) <= 160 && $id !== '.' && $id !== '..'
            && ! preg_match('#[/\\\\\x00-\x1f]#', $id) && ! str_contains($id, '..');
    }

    /** A relative path inside an item that is safe to put in a zip (no zip-slip for players). */
    public static function safeRelative(string $rel): bool
    {
        if ($rel === '' || str_starts_with($rel, '/') || str_contains($rel, '\\') || preg_match('/[\x00-\x1f]/', $rel) || strlen($rel) > 400) {
            return false;
        }
        foreach (explode('/', $rel) as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                return false;
            }
        }

        return true;
    }

    private static function folder(string $p): string
    {
        $p = trim(str_replace('\\', '/', $p), '/');

        return $p === '' ? '' : $p . '/';
    }

    /** "version" from ui/ui_car.json or ui/ui_track.json; CM compares it with the installed one. */
    private function version(string $kind, array $files): string
    {
        $want = $kind === 'cars' ? 'ui/ui_car.json' : 'ui/ui_track.json';
        foreach ($files as $f) {
            if (strcasecmp($f['rel'], $want) === 0 && $f['size'] < 1_000_000) {
                try {
                    $raw = (string) $this->client()->getObject(['Bucket' => $this->bucket(), 'Key' => $f['key']])['Body'];
                    $v = \AcManager\Support\LooseJson::decode($raw)['version'] ?? '';

                    return is_scalar($v) ? mb_substr(trim((string) $v), 0, 40) : '';
                } catch (\Throwable) {
                    return '';
                }
            }
        }

        return '';
    }
}
