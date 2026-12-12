<?php

namespace AcManager\Support;

use App\Models\Server;

final class Access
{
    /** Which servers get the AC pages: see "detect" in config/assetto-corsa-manager.php. */
    public static function isAcServer(Server $server): bool
    {
        $startup = strtolower((string) ($server->startup ?? ''));
        $egg = strtolower((string) ($server->egg?->name ?? ''));
        $detect = (array) config('assetto-corsa-manager.detect', []);

        foreach (self::words($detect['egg_ids'] ?? []) as $id) {
            if ((string) $server->egg_id === $id) {
                return true;
            }
        }
        foreach (self::words($detect['exclude'] ?? ['competizione']) as $word) {
            if (str_contains($egg, $word)) {
                return false;
            }
        }
        foreach (self::words($detect['startup_contains'] ?? ['assettoserver']) as $word) {
            if (str_contains($startup, $word)) {
                return true;
            }
        }
        foreach (self::words($detect['egg_name_contains'] ?? ['assetto corsa']) as $word) {
            if (str_contains($egg, $word)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> lower-case, from an array or a comma-separated string */
    private static function words(array|string|null $value): array
    {
        $list = is_array($value) ? $value : explode(',', (string) $value);

        return array_values(array_filter(array_map(fn ($v) => strtolower(trim((string) $v)), $list), fn ($v) => $v !== ''));
    }

    /** Owner, root admins and subusers holding every listed permission (e.g. "file.update"). */
    public static function allows(Server $server, $user, array $permissions): bool
    {
        if (! $user) {
            return false;
        }
        try {
            if (method_exists($user, 'isRootAdmin') && $user->isRootAdmin()) {
                return true;
            }
            if ((int) $server->owner_id === (int) $user->id) {
                return true;
            }
            $subuser = $server->subusers()->where('user_id', $user->id)->first();
            if (! $subuser) {
                return false;
            }
            $have = array_map(fn ($p) => is_object($p) && property_exists($p, 'value') ? $p->value : (string) $p, (array) $subuser->permissions);
            foreach ($permissions as $needed) {
                if (! in_array($needed, $have, true)) {
                    return false;
                }
            }

            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}
