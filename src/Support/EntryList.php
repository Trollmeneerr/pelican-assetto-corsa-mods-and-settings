<?php

namespace AcManager\Support;

/** entry_list.ini <-> array of slots. */
final class EntryList
{
    private const STANDARD = ['MODEL', 'SKIN', 'SPECTATOR_MODE', 'DRIVERNAME', 'TEAM', 'GUID', 'BALLAST', 'RESTRICTOR'];

    private const DEFAULTS = ['SPECTATOR_MODE' => '0', 'BALLAST' => '0', 'RESTRICTOR' => '0'];

    /** @return list<array<string, string>> */
    public static function parse(string $text): array
    {
        $slots = [];
        foreach (Ini::parse($text) as $section => $pairs) {
            if (preg_match('/^CAR_(\d+)$/i', (string) $section, $m)) {
                $slots[(int) $m[1]] = $pairs;
            }
        }
        ksort($slots);

        return array_values($slots);
    }

    /** @param list<array<string, mixed>> $slots */
    public static function dump(array $slots): string
    {
        $out = '';
        foreach (array_values($slots) as $i => $slot) {
            $out .= "[CAR_$i]\n";
            $written = [];
            foreach (self::STANDARD as $key) {
                $value = Ini::clean($slot[$key] ?? self::DEFAULTS[$key] ?? '');
                $out .= "$key=$value\n";
                $written[$key] = true;
            }
            foreach ($slot as $key => $value) {
                if (isset($written[$key]) || str_starts_with((string) $key, '_')) {
                    continue;
                }
                $value = Ini::clean($value);
                if ($value === '' && $key === 'AI') {
                    continue;
                }
                $out .= "$key=$value\n";
            }
            $out .= "\n";
        }

        return rtrim($out) . "\n";
    }

    /** Slot types a grid slot can have. */
    public const ROLES = ['player' => 'Player', 'auto' => 'AI (player can take over)', 'fixed' => 'AI only', 'spectator' => 'Spectator'];

    /**
     * New slots for the given cars.
     *
     * @param  list<array>  $cars  catalog cars (id, skins)
     * @param  string  $skins  "random" or "first"
     * @return list<array<string, string>>
     */
    public static function newSlots(array $cars, int $perCar, string $role, string $skins): array
    {
        $slots = [];
        foreach ($cars as $car) {
            $available = array_values($car['skins'] ?? []);
            for ($i = 0; $i < max(1, min(200, $perCar)); $i++) {
                $slots[] = [
                    'MODEL' => (string) $car['id'],
                    'SKIN' => $available === [] ? '' : ($skins === 'first' ? $available[0] : $available[array_rand($available)]),
                    'SPECTATOR_MODE' => $role === 'spectator' ? '1' : '0',
                    'AI' => in_array($role, ['auto', 'fixed'], true) ? $role : '',
                    'DRIVERNAME' => $role === 'spectator' ? 'Spectator' : '',
                ];
            }
        }

        return $slots;
    }

    /** Unique car models in first-appearance order, as used for the CARS= line. */
    public static function models(array $slots): array
    {
        $seen = [];
        foreach ($slots as $slot) {
            $m = trim((string) ($slot['MODEL'] ?? ''));
            if ($m !== '') {
                $seen[$m] = true;
            }
        }

        return array_keys($seen);
    }
}
