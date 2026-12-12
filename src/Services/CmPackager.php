<?php

namespace AcManager\Services;

use AcManager\Support\Fs;

/**
 * Builds one zip per car / skin / track / weather from the loose files in the bucket and stores it in the
 * packages folder. A zip is only rebuilt when the files behind it change (the fingerprint is in its name).
 * Zips use the standard Content Manager layout: content/cars/<id>/..., content/tracks/<id>/... etc.
 */
final class CmPackager
{
    /** Already-compressed formats: stored, not deflated (saves CPU, same size). */
    private const STORE_EXT = ['jpg', 'jpeg', 'png', 'ogg', 'bank', 'acd', 'zip', '7z', 'rar', 'mp3', 'webp'];

    public function __construct(private S3Content $s3) {}

    /** Package key for an item; $sub is the skin id for skins. */
    public function key(string $kind, string $id, string $fingerprint, ?string $sub = null): string
    {
        return $this->s3->packagesPrefix()
            . ($sub === null ? $kind . '/' . $id : 'skins/' . $id . '/' . $sub)
            . '-' . $fingerprint . '.zip';
    }

    /**
     * An archive that already sits next to the folder (cars/<id>.zip) is copied into the packages folder
     * as it is, so every download link points inside that one folder.
     */
    public function ensureCopy(string $kind, string $id, array $archive): string
    {
        $ext = strtolower(pathinfo($archive['key'], PATHINFO_EXTENSION));
        $key = $this->s3->packagesPrefix() . $kind . '/' . $id . '-' . substr(sha1($archive['etag'] . $archive['size']), 0, 12) . '.' . $ext;
        if (! $this->s3->exists($key)) {
            $this->s3->client()->copy($this->s3->bucket(), $archive['key'], $this->s3->bucket(), $key, 'private', [
                'params' => ['ContentDisposition' => 'attachment; filename="' . self::asciiName(basename($key)) . '"'],
            ]);
            $this->deleteOld($kind, $id, $key, null);
        }

        return $key;
    }

    public function exists(string $key): bool
    {
        return $this->s3->exists($key);
    }

    /**
     * Makes sure the zip exists in the bucket and returns its key.
     *
     * @param  list<array{key:string,size:int,etag:string,rel:string}>  $files  for a skin: only that skin's files
     * @param  callable(string):void|null  $progress
     */
    public function ensure(string $kind, string $id, array $files, ?string $skin = null, ?callable $progress = null): string
    {
        if ($files === []) {
            throw new \RuntimeException('Nothing to package for ' . $id . '.');
        }
        $key = $this->key($kind, $id, S3Content::fingerprint($files), $skin);
        if ($this->s3->exists($key)) {
            return $key;
        }

        $label = $skin === null ? $id : $id . ' / ' . $skin;
        $total = array_sum(array_column($files, 'size'));
        $work = storage_path('app/ac-manager/cm-build/' . bin2hex(random_bytes(8)));
        @mkdir($work . '/files', 0700, true);
        $free = @disk_free_space($work);
        if ($free !== false && $free < $total * 2.2 + 200 * 1024 * 1024) {
            Fs::rrmdir($work);
            throw new \RuntimeException('Not enough free disk on the panel to package ' . $label . ' (' . ModInstaller::human((int) ($total * 2.2)) . ' needed).');
        }

        try {
            $base = $kind === 'skins'
                ? 'content/cars/' . $id . '/skins/' . $skin . '/'
                : 'content/' . $kind . '/' . $id . '/';
            $zipPath = $work . '/package.zip';
            $zip = new \ZipArchive;
            if ($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException('Could not create a zip on the panel.');
            }
            $done = 0;
            foreach ($files as $i => $f) {
                $local = $work . '/files/' . $i;
                $this->s3->client()->getObject(['Bucket' => $this->s3->bucket(), 'Key' => $f['key'], 'SaveAs' => $local]);
                $name = $base . $f['rel'];
                $zip->addFile($local, $name);
                if (in_array(strtolower(pathinfo($f['rel'], PATHINFO_EXTENSION)), self::STORE_EXT, true)) {
                    $zip->setCompressionName($name, \ZipArchive::CM_STORE);
                }
                $done += $f['size'];
                if ($progress && ($i % 25 === 0)) {
                    $progress('Downloading ' . $label . ' (' . (int) ($total ? $done * 100 / $total : 100) . '%)');
                }
            }
            $progress && $progress('Zipping ' . $label);
            if (! $zip->close()) {
                throw new \RuntimeException('Zipping ' . $label . ' failed.');
            }
            Fs::rrmdir($work . '/files');

            $progress && $progress('Uploading ' . $label . ' (' . ModInstaller::human((int) filesize($zipPath)) . ')');
            $this->s3->client()->upload($this->s3->bucket(), $key, fopen($zipPath, 'rb'), 'private', [
                'params' => ['ContentType' => 'application/zip', 'ContentDisposition' => 'attachment; filename="' . self::asciiName(basename($key)) . '"'],
                'part_size' => 64 * 1024 * 1024,
            ]);
            $this->deleteOld($kind, $id, $key, $skin);
        } finally {
            Fs::rrmdir($work);
        }

        return $key;
    }

    /** Removes zips of earlier versions of the same item. */
    private function deleteOld(string $kind, string $id, string $current, ?string $skin): void
    {
        $stem = $this->s3->packagesPrefix() . ($skin === null ? $kind . '/' . $id : 'skins/' . $id . '/' . $skin) . '-';
        $old = [];
        foreach ($this->s3->objects($stem, 5000) as $o) {
            if ($o['key'] !== $current && preg_match('/^[0-9a-f]{12}\.(zip|7z|rar)$/', substr($o['key'], strlen($stem)))) {
                $old[] = ['Key' => $o['key']];
            }
        }
        foreach (array_chunk($old, 500) as $chunk) {
            $this->s3->client()->deleteObjects(['Bucket' => $this->s3->bucket(), 'Delete' => ['Objects' => $chunk]]);
        }
    }

    private static function asciiName(string $name): string
    {
        return preg_replace('/[^A-Za-z0-9._ -]/', '_', $name) ?? 'package.zip';
    }
}
