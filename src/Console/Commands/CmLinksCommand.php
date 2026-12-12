<?php

namespace AcManager\Console\Commands;

use AcManager\Services\CmLinks;
use AcManager\Services\S3Content;
use AcManager\Services\WingsClient;
use App\Models\Server;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class CmLinksCommand extends Command
{
    protected $signature = 'ac-manager:cm-links {uuid}';

    protected $description = 'Scan the content bucket and write Content Manager download links for an Assetto Corsa server';

    public function handle(): int
    {
        $uuid = (string) $this->argument('uuid');
        set_time_limit(0);
        ini_set('memory_limit', (string) config('assetto-corsa-manager.worker_memory', '1G'));

        $server = Server::query()->where('uuid', $uuid)->first();
        if (! $server) {
            $this->error('Server not found.');

            return self::FAILURE;
        }
        $links = CmLinks::for($server);

        // One run per server at a time; a run that is asked for meanwhile happens right after.
        $lock = Cache::lock('acm:cm-links:' . $uuid, 6 * 3600);
        if (! $lock->get()) {
            $this->line('Already running; the running scan will pick up the change.');
            $links->patchState(['again' => true]);

            return self::SUCCESS;
        }

        try {
            do {
                $links->patchState(['again' => false]);
                $result = $this->once($server, $links);
            } while ($result === self::SUCCESS && ! empty($links->state()['again']));

            return $result;
        } finally {
            $lock->release();
        }
    }

    private function once(Server $server, CmLinks $links): int
    {
        $started = time();
        $links->patchState(['phase' => 'running', 'message' => 'Starting', 'startedAt' => $started, 'heartbeat' => $started]);
        $progress = function (string $message) use ($links) {
            $links->patchState(['message' => $message, 'heartbeat' => time()]);
            $this->line($message);
        };

        try {
            $result = $links->run(WingsClient::forServer($server), S3Content::fromConfig(), $progress);
            $state = $links->state();
            $links->patchState([
                'phase' => 'done',
                'message' => $result['warnings'] ? implode("\n", array_slice($result['warnings'], 0, 5)) : '',
                'items' => $result['items'],
                'finishedAt' => time(),
                'restartNeeded' => ! empty($state['restartNeeded']) || $result['changed'],
            ]);

            return self::SUCCESS;
        } catch (\Throwable $e) {
            report($e);
            $links->patchState([
                'phase' => 'error',
                'message' => ($e instanceof \RuntimeException || $e instanceof \InvalidArgumentException) && ! $e instanceof \Aws\Exception\AwsException
                    ? $e->getMessage()
                    : 'The scan failed (' . ($e instanceof \Aws\Exception\AwsException ? 'storage error ' . ($e->getAwsErrorCode() ?: $e->getStatusCode()) : class_basename($e)) . '). Check the panel log.',
                'finishedAt' => time(),
            ]);
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }
}
