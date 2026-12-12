<?php

namespace AcManager\Support;

use App\Models\Server;

final class Access
{
    public static function isAcServer(Server $server): bool
    {
        $startup = strtolower((string) ($server->startup ?? ''));
        $egg = strtolower((string) ($server->egg?->name ?? ''));

        return str_contains($startup, 'assettoserver') || str_contains($egg, 'assetto corsa');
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
