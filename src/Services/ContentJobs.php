<?php

namespace AcManager\Services;

use AcManager\Support\Fs;
use AcManager\Support\JobStore;
use App\Models\Server;
use Symfony\Component\Process\PhpExecutableFinder;

/**
 * Upload / install jobs for one server: where they live on the panel disk, how a plan is confirmed,
 * and how the background worker is started. Shared by the JSON API and the AC Content page.
 */
final class ContentJobs
{
    public function __construct(private Server $server) {}

    public static function for(Server $server): self
    {
        return new self($server);
    }

    public function base(): string
    {
        return storage_path('app/ac-manager/' . $this->server->uuid);
    }

    public function store(): JobStore
    {
        return new JobStore($this->base());
    }

    public function uploadsDir(): string
    {
        $dir = $this->base() . '/uploads';
        @mkdir($dir, 0700, true);

        return $dir;
    }

    /** Drops half-finished uploads and old jobs, so an abandoned 30 GB upload doesn't sit on the panel disk forever. */
    public function cleanup(): void
    {
        $maxAge = max(1, (int) config('assetto-corsa-manager.stale_hours', 24)) * 3600;
        foreach (glob($this->uploadsDir() . '/*') ?: [] as $file) {
            if (@filemtime($file) < time() - $maxAge) {
                @unlink($file);
            }
        }
        foreach (glob($this->base() . '/jobs/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $job = @json_decode((string) @file_get_contents($dir . '/job.json'), true);
            $busy = in_array($job['phase'] ?? '', ['extracting', 'installing', 'receiving'], true);
            if (! $busy && @filemtime($dir) < time() - $maxAge) {
                Fs::rrmdir($dir);
            }
        }
    }

    /**
     * Applies the choices from the review step to a ready job and starts the install.
     *
     * @param  array<int|string, array{include?:bool,name?:string,root?:string,action?:string}>  $choices  keyed by plan item id
     */
    public function confirm(string $jobId, array $choices): void
    {
        $jobs = $this->store();
        $data = $jobs->get($jobId);
        if (! $data || ($data['phase'] ?? '') !== 'ready') {
            throw new \RuntimeException('This upload is no longer waiting for review.');
        }

        $plan = [];
        foreach ($data['plan'] as $item) {
            $c = $choices[$item['id']] ?? [];
            $item['include'] = (bool) ($c['include'] ?? false);
            $item['action'] = in_array($c['action'] ?? '', ['install', 'skip', 'replace', 'merge'], true) ? $c['action'] : $item['action'];
            if ($item['kind'] === 'other' || $item['kind'] === 'skin' || $item['root'] === '') {
                $item['root'] = trim((string) ($c['root'] ?? $item['root']), '/ ');
            }
            if ($item['kind'] !== 'other') {
                $item['name'] = Fs::safeName((string) ($c['name'] ?? $item['name']));
            }
            if ($item['include'] && $item['root'] !== '' && ! ModInstaller::validRoot($item['root'])) {
                throw new \InvalidArgumentException('Destination folder "' . $item['root'] . '" is not allowed.');
            }
            if ($item['include'] && $item['action'] === 'skip') {
                $item['include'] = false;
            }
            $plan[] = $item;
        }

        if (! array_filter($plan, fn ($p) => $p['include'])) {
            throw new \InvalidArgumentException('Nothing is selected to install.');
        }

        $jobs->patch($jobId, ['plan' => $plan, 'phase' => 'installing', 'message' => 'Starting install', 'progress' => 0]);
        Catalog::forget($this->server);
        $this->spawn($jobId, 'install');
    }

    /** Runs the artisan command detached, so big installs outlive the web request and need no queue worker. */
    public function spawn(string $jobId, string $step): void
    {
        $php = (new PhpExecutableFinder)->find(false) ?: 'php';
        $log = $this->store()->dir($jobId) . '/run.log';
        $cmd = sprintf(
            'nohup %s %s ac-manager:run %s %s %s > %s 2>&1 < /dev/null &',
            escapeshellarg($php),
            escapeshellarg(base_path('artisan')),
            escapeshellarg($this->server->uuid),
            escapeshellarg($jobId),
            escapeshellarg($step),
            escapeshellarg($log)
        );
        proc_close(proc_open($cmd, [], $pipes, base_path()));
    }

    /** @return array{phase:string,message:string,plan:array,progress:int,name:string}|null */
    public function status(string $jobId): ?array
    {
        try {
            $data = $this->store()->get($jobId);
        } catch (\InvalidArgumentException) {
            return null;
        }
        if (! $data) {
            return null;
        }

        return [
            'phase' => (string) ($data['phase'] ?? ''),
            'message' => (string) ($data['message'] ?? ''),
            'plan' => (array) ($data['plan'] ?? []),
            'progress' => (int) ($data['progress'] ?? 0),
            'name' => (string) ($data['name'] ?? ''),
        ];
    }
}
