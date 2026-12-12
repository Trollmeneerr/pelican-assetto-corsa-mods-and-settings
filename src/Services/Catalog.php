<?php

namespace AcManager\Services;

use AcManager\Support\EntryList;
use App\Models\Server;
use Illuminate\Support\Facades\Cache;

/**
 * One place that answers "what cars, tracks and weather are installed on this server?".
 * Used by the JSON API and by the Filament pages, so both see the same data and the same caching rules:
 * with panel caching on, the catalog lives on the panel disk; otherwise it is kept in the app cache for 10 minutes.
 */
final class Catalog
{
    /** @return array{cars:list<array>,tracks:list<array>,weather:list<array>,usedCars:list<string>} */
    public static function get(Server $server, bool $refresh = false): array
    {
        $cache = PanelCache::forServer($server);

        if ($cache->isEnabled()) {
            if (! $refresh && $cache->hasCatalog() && ($catalog = $cache->getCatalog()) !== null) {
                return self::withUsedCars($server, $catalog, $cache);
            }
            try {
                $wings = WingsClient::forServer($server);
                $catalog = (new ModCatalog($wings))->build();
                $catalog['usedCars'] = self::usedCars($wings);
                $cache->saveCatalog($catalog);
                $cache->warmup($wings, PanelCache::collectPrimaryThumbnailPaths($catalog));

                return self::normalize($catalog);
            } catch (\Throwable $e) {
                if ($cache->hasCatalog() && ($cached = $cache->getCatalog()) !== null) {
                    return self::normalize($cached);
                }
                throw $e;
            }
        }

        $key = self::key($server);
        if ($refresh) {
            Cache::forget($key);
        }
        $wings = WingsClient::forServer($server);
        $catalog = Cache::remember($key, 600, fn () => (new ModCatalog($wings))->build());
        $catalog['usedCars'] = self::usedCars($wings);

        return self::normalize($catalog);
    }

    public static function forget(Server|string $server): void
    {
        Cache::forget(self::key($server));
        PanelCache::forServer($server)->forgetCatalog();
    }

    public static function key(Server|string $server): string
    {
        return 'acm:catalog:' . ($server instanceof Server ? $server->uuid : $server);
    }

    private static function withUsedCars(Server $server, array $catalog, PanelCache $cache): array
    {
        if (! isset($catalog['usedCars'])) {
            try {
                $catalog['usedCars'] = self::usedCars(WingsClient::forServer($server));
                $cache->saveCatalog($catalog);
            } catch (\Throwable) {
                $catalog['usedCars'] = [];
            }
        }

        return self::normalize($catalog);
    }

    /** @return list<string> */
    private static function usedCars(WingsClient $wings): array
    {
        try {
            return EntryList::models(EntryList::parse($wings->read(ServerConfig::ENTRIES) ?? ''));
        } catch (\Throwable) {
            return [];
        }
    }

    private static function normalize(array $catalog): array
    {
        return [
            'cars' => array_values($catalog['cars'] ?? []),
            'tracks' => array_values($catalog['tracks'] ?? []),
            'weather' => array_values($catalog['weather'] ?? []),
            'usedCars' => array_values($catalog['usedCars'] ?? []),
        ];
    }
}
