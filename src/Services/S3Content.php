<?php

namespace AcManager\Services;

use Aws\S3\S3Client;

/**
 * Read access to the AC content bucket and write access to its packages folder.
 * Settings come from config('assetto-corsa-manager.s3'), see config/assetto-corsa-manager.php.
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
        return new self((array) config('assetto-corsa-manager.s3', []));
    }

    public function configured(): bool
    {
        return $this->bucket() !== '' && (string) ($this->cfg['key'] ?? '') !== '' && (string) ($this->cfg['secret'] ?? '') !== '';
    }

    public function bucket(): string
    {
        return trim((string) ($this->cfg['bucket'] ?? ''));
    }

    public function packagesPrefix(): string
    {
        return self::folder((string) ($this->cfg['packages_prefix'] ?? '') ?: 'cm-packages/');
    }

    public function publicUrl(): string
    {
        return rtrim(trim((string) ($this->cfg['public_url'] ?? '')), '/');
    }

    public function client(): S3Client
    {
        if ($this->client === null) {
            if (! $this->configured()) {
                throw new \RuntimeException('Content storage is not set up. An admin can fill it in on the plugin settings page.');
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
            $this->client = new S3Client($config);
        }

        return $this->client;
    }

    /** "content/" if the bucket holds a full AC content folder, "" if cars/ and tracks/ sit at the root, or the configured folder. */
    public function prefix(): string
    {
        if ($this->prefix !== null) {
            return $this->prefix;
        }
        $set = trim((string) ($this->cfg['prefix'] ?? ''));
        if ($set !== '' && $set !== '/') {
            return $this->prefix = self::folder($set);
        }
        $root = $this->folders('');
        foreach (['content/', 'Content/'] as $p) {
            if (in_array(rtrim($p, '/'), $root, true)) {
                return $this->prefix = $p;
            }
        }
        if (array_intersect(['cars', 'tracks', 'weather'], $root)) {
            return $this->prefix = '';
        }
        throw new \RuntimeException('No cars/, tracks/ or weather/ folder was found in bucket "' . $this->bucket() . '" (also looked in content/). Set the content folder on the plugin settings page.');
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
    public function item(string $kind, string $id): array
    {
        if (! in_array($kind, self::KINDS, true) || ! self::validId($id)) {
            throw new \InvalidArgumentException('Invalid item.');
        }
        $base = $this->prefix() . $kind . '/' . $id;
        $files = [];
        $archive = null;
        foreach ($this->objects($base) as $o) {
            $rest = substr($o['key'], strlen($base));
            if (str_starts_with($rest, '/')) {
                $rel = substr($rest, 1);
                if ($rel !== '' && ! str_ends_with($rel, '/') && self::safeRelative($rel)) {
                    $files[] = $o + ['rel' => $rel];
                }
            } elseif ($rest !== '' && $archive === null && preg_match('/^\.(' . implode('|', self::ARCHIVE_EXT) . ')$/i', $rest)) {
                $archive = $o;
            }
        }
        usort($files, fn ($a, $b) => strcmp($a['rel'], $b['rel']));

        return ['found' => $files !== [] || $archive !== null, 'files' => $files, 'archive' => $archive, 'version' => $kind === 'weather' ? '' : $this->version($kind, $files)];
    }

    /** Short hash of every file's path, size and ETag: changes when the content changes. */
    public static function fingerprint(array $files): string
    {
        $ctx = hash_init('sha1');
        foreach ($files as $f) {
            hash_update($ctx, $f['rel'] . "\0" . $f['size'] . "\0" . $f['etag'] . "\n");
        }

        return substr(hash_final($ctx), 0, 12);
    }

    public function exists(string $key): bool
    {
        return $this->client()->doesObjectExistV2($this->bucket(), $key);
    }

    /** Writes and removes a tiny file in the packages folder, so a read-only key is caught at setup. */
    public function checkWrite(): void
    {
        $key = $this->packagesPrefix() . '.write-check-' . bin2hex(random_bytes(4));
        $this->client()->putObject(['Bucket' => $this->bucket(), 'Key' => $key, 'Body' => 'ok']);
        $this->client()->deleteObject(['Bucket' => $this->bucket(), 'Key' => $key]);
    }

    private const POLICY_SID = 'AcManagerPublicPackages';

    public function packagesArePublic(): bool
    {
        foreach ($this->policy()['Statement'] ?? [] as $st) {
            if (($st['Sid'] ?? '') === self::POLICY_SID) {
                return true;
            }
        }

        return false;
    }

    /**
     * Adds or removes one bucket-policy statement: anonymous s3:GetObject on the packages folder only.
     * Other statements in the policy are kept as they are.
     */
    public function setPackagesPublic(bool $public): void
    {
        try {
            $policy = $this->policy();
        } catch (\Throwable $e) {
            if (! $public) {
                return;   // nothing of ours to remove if the policy can't even be read
            }
            throw $e;
        }
        $statements = array_values(array_filter((array) ($policy['Statement'] ?? []), fn ($st) => ($st['Sid'] ?? '') !== self::POLICY_SID));
        $had = count($statements) !== count((array) ($policy['Statement'] ?? []));
        if (! $public && ! $had) {
            return;
        }
        if ($public) {
            $statements[] = [
                'Sid' => self::POLICY_SID,
                'Effect' => 'Allow',
                'Principal' => ['AWS' => ['*']],
                'Action' => ['s3:GetObject'],
                'Resource' => ['arn:aws:s3:::' . $this->bucket() . '/' . $this->packagesPrefix() . '*'],
            ];
        }
        if ($statements === []) {
            $this->client()->deleteBucketPolicy(['Bucket' => $this->bucket()]);

            return;
        }
        $this->client()->putBucketPolicy([
            'Bucket' => $this->bucket(),
            'Policy' => json_encode(['Version' => $policy['Version'] ?? '2012-10-17', 'Statement' => $statements], JSON_UNESCAPED_SLASHES),
        ]);
    }

    private function policy(): array
    {
        try {
            $raw = (string) $this->client()->getBucketPolicy(['Bucket' => $this->bucket()])['Policy'];
        } catch (\Aws\S3\Exception\S3Exception $e) {
            if (in_array($e->getAwsErrorCode(), ['NoSuchBucketPolicy', 'NoSuchPolicy'], true) || $e->getStatusCode() === 404) {
                return [];
            }
            throw $e;
        }
        $data = json_decode($raw, true);
        if (! is_array($data)) {
            return [];
        }
        if (isset($data['Statement']['Effect'])) {
            $data['Statement'] = [$data['Statement']];   // a single statement may be written without a list
        }

        return $data;
    }

    /** Download URL players get for a package key. */
    public function urlFor(string $key, ?string $proxyBase = null): string
    {
        $path = implode('/', array_map('rawurlencode', explode('/', $key)));
        $public = $this->publicUrl();
        if ($public !== '') {
            return $public . '/' . $path;   // the public URL points at the bucket itself
        }

        return rtrim((string) $proxyBase, '/') . '/' . substr($path, strlen($this->packagesPrefix()));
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
