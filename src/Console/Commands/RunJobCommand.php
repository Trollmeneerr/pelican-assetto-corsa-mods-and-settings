<?php

namespace AcManager\Console\Commands;

use AcManager\Services\CmLinks;
use AcManager\Services\ModCatalog;
use AcManager\Services\ModInstaller;
use AcManager\Services\PanelCache;
use AcManager\Services\ServerConfig;
use AcManager\Services\WingsClient;
use AcManager\Support\EntryList;
use AcManager\Support\Fs;
use AcManager\Support\JobStore;
use App\Models\Server;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class RunJobCommand extends Command
{
    protected $signature = 'ac-manager:run {uuid} {job} {step : prepare|install}';

    protected $description = 'Background worker for Assetto Corsa Manager mod installs';

    public function handle(): int
    {
        $uuid = (string) $this->argument('uuid');
        $id = (string) $this->argument('job');
        $jobs = new JobStore(storage_path('app/ac-manager/' . $uuid));
        set_time_limit(0);
        ini_set('memory_limit', (string) config('assetto-corsa-manager.worker_memory', '1G'));

        try {
            $server = Server::query()->where('uuid', $uuid)->firstOrFail();
            $wings = WingsClient::forServer($server);
            $installer = new ModInstaller($jobs);
            if ($this->argument('step') === 'prepare') {
                $installer->prepare($id, $wings);
            } else {
                $installer->install($id, $wings, $uuid);
                Cache::forget('acm:catalog:' . $uuid);
                CmLinks::queue($server);   // newly installed content may now be linkable

                // Update panel catalog cache and pre-cache primary thumbnails in background
                try {
                    $cache = PanelCache::forServer($uuid);
                    $catalog = (new ModCatalog($wings))->build();
                    $catalog['usedCars'] = EntryList::models(EntryList::parse($wings->read(ServerConfig::ENTRIES) ?? ''));
                    $cache->saveCatalog($catalog);
                    $cache->warmup($wings, PanelCache::collectPrimaryThumbnailPaths($catalog));
                } catch (\Throwable) {
                }
            }
        } catch (\Throwable $e) {
            report($e);
            $message = $e instanceof \RuntimeException || $e instanceof \InvalidArgumentException
                ? $e->getMessage()
                : 'The game server node rejected the files (' . class_basename($e) . '). Check the panel log.';
            if ($jobs->get($id)) {
                $jobs->patch($id, ['phase' => 'error', 'message' => $message]);
                Fs::rrmdir($jobs->dir($id) . '/extracted');
            }

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
