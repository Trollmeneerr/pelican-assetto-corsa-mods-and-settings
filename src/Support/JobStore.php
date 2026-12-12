<?php

namespace AcManager\Support;

/** Tiny file-backed job state, so installs keep running after the browser request ends. */
final class JobStore
{
    public function __construct(private string $base) {}

    public function create(array $initial = []): string
    {
        $this->purgeOld();
        $id = bin2hex(random_bytes(8));
        @mkdir($this->dir($id), 0700, true);
        $this->save($id, $initial + ['phase' => 'queued', 'message' => '', 'plan' => [], 'created' => time()]);

        return $id;
    }

    public function dir(string $id): string
    {
        if (! preg_match('/^[a-f0-9]{16}$/', $id)) {
            throw new \InvalidArgumentException('bad job id');
        }

        return $this->base . '/jobs/' . $id;
    }

    public function get(string $id): ?array
    {
        $file = $this->dir($id) . '/job.json';
        if (! is_file($file)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($file), true);

        return is_array($data) ? $data : null;
    }

    public function save(string $id, array $data): void
    {
        $file = $this->dir($id) . '/job.json';
        $tmp = $file . '.' . getmypid() . '.tmp';
        file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        rename($tmp, $file);
    }

    public function patch(string $id, array $changes): array
    {
        $data = array_replace($this->get($id) ?? [], $changes);
        $this->save($id, $data);

        return $data;
    }

    public function delete(string $id): void
    {
        Fs::rrmdir($this->dir($id));
    }

    private function purgeOld(int $maxAge = 86400): void
    {
        foreach (glob($this->base . '/jobs/*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (filemtime($dir) < time() - $maxAge) {
                Fs::rrmdir($dir);
            }
        }
    }
}
