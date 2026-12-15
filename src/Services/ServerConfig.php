<?php

namespace AcManager\Services;

use AcManager\Support\CspPayload;
use AcManager\Support\EntryList;
use AcManager\Support\Ini;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/** Reads and writes cfg/server_cfg.ini, cfg/entry_list.ini, cfg/extra_cfg.yml, cfg/csp_extra_options.ini and cfg/welcome.txt. */
final class ServerConfig
{
    public const SERVER = 'cfg/server_cfg.ini';

    public const ENTRIES = 'cfg/entry_list.ini';

    public const EXTRA = 'cfg/extra_cfg.yml';

    public const CSP_OPTIONS = 'cfg/csp_extra_options.ini';

    public const WELCOME = 'cfg/welcome.txt';

    public const CM_WELCOME = 'cfg/cm_welcome.txt';

    public const TRACK_PARAMS = 'cfg/data_track_params.ini';

    public function __construct(
        private WingsClient $wings,
        private mixed $serverModel = null,
    ) {}

    public function read(): array
    {
        $rawServer = $this->wings->read(self::SERVER);
        $server = Ini::parse($rawServer ?? '');
        if (self::sanitizeWeatherSections($server)) {
            $dumped = Ini::dump($server);
            if ($dumped !== ($rawServer ?? '')) {
                $this->backupAndWrite(self::SERVER, $dumped, $rawServer);
            }
        }
        $extra = $this->readExtra();
        $cspRaw = $this->wings->read(self::CSP_OPTIONS);
        $csp = Ini::parse($cspRaw ?? '');

        // Decode cfg/cm_welcome.txt or cfg/welcome.txt to extract visible text and any hidden $CSP0: payload (Vanilla acServer - Option B)
        $welcomePath = self::CM_WELCOME;
        if (is_array($server) && isset($server['SERVER']['WELCOME_MESSAGE']) && trim((string) $server['SERVER']['WELCOME_MESSAGE']) !== '') {
            $welcomePath = trim((string) $server['SERVER']['WELCOME_MESSAGE']);
        }

        $welcomeRaw = $this->wings->read($welcomePath);
        if ($welcomeRaw === null && $welcomePath !== self::WELCOME) {
            $welcomeRaw = $this->wings->read(self::WELCOME);
        }
        if ($welcomeRaw === null && $welcomePath !== self::CM_WELCOME) {
            $welcomeRaw = $this->wings->read(self::CM_WELCOME);
        }
        $welcomeRaw ??= '';

        $welcomeDecoded = CspPayload::decode($welcomeRaw);

        // If csp_extra_options.ini is empty or absent, check if welcome.txt has encoded CSP INI
        if (empty($csp) && $welcomeDecoded['hasPayload']) {
            $csp = Ini::parse($welcomeDecoded['ini']);
        }

        // Check if checksum verification is disabled in extra_cfg.yml (MissingCarChecksums)
        $checksumsDisabled = true;
        if ($extra['treeOk'] && is_object($extra['tree'])) {
            $ice = $extra['tree']->IgnoreConfigurationErrors ?? null;
            if (is_object($ice) && isset($ice->MissingCarChecksums)) {
                $checksumsDisabled = (bool) $ice->MissingCarChecksums;
            }
        }

        if (! is_array($server)) {
            $server = [];
        }
        $server['SERVER'] = $server['SERVER'] ?? [];
        $server['SERVER']['DISABLE_CHECKSUMS'] ??= $checksumsDisabled ? '1' : '0';
        $server['SERVER']['WELCOME_MESSAGE'] ??= self::CM_WELCOME;
        if (isset($server['SERVER']['TRACK'])) {
            $server['SERVER']['TRACK'] = self::cleanTrackName((string) $server['SERVER']['TRACK']);
        }

        // Ensure network ports are valid and never bound to 0
        $this->resolveGamePorts($server);
        $httpPort = (int) ($server['SERVER']['HTTP_PORT'] ?? 0);
        if ($httpPort <= 0) {
            $httpPort = $this->resolveHttpPort($server);
            $server['SERVER']['HTTP_PORT'] = (string) $httpPort;
            $dumped = Ini::dump($server);
            if ($dumped !== ($rawServer ?? '')) {
                $this->backupAndWrite(self::SERVER, $dumped, $rawServer);
            }
        }

        // Detect installed plugins in the server's plugins/ directory
        $installedPlugins = [];
        try {
            $items = $this->wings->list('plugins');
            foreach ($items as $item) {
                $name = (string) ($item['name'] ?? '');
                if (preg_match('/^([A-Za-z0-9_]+)\.dll$/i', $name, $m)) {
                    $installedPlugins[] = $m[1];
                } elseif (! WingsClient::isFile($item) && preg_match('/^[A-Za-z0-9_]+$/', $name)) {
                    $installedPlugins[] = $name;
                }
            }
            $installedPlugins = array_values(array_unique($installedPlugins));
            sort($installedPlugins, SORT_NATURAL | SORT_FLAG_CASE);
        } catch (\Throwable) {
        }

        return [
            'server' => $server ?: new \stdClass,
            'entries' => EntryList::parse($this->wings->read(self::ENTRIES) ?? ''),
            'extra' => $extra,
            'installedPlugins' => $installedPlugins,
            'csp' => $csp ?: new \stdClass,
            'cspExists' => $cspRaw !== null,
            'welcomeText' => $welcomeDecoded['visibleText'] ?: 'Welcome to the server!',
            'welcomeHasCsp' => $welcomeDecoded['hasPayload'],
            'defaultHttpPort' => $httpPort,
            'defaultUdpPort' => (int) ($server['SERVER']['UDP_PORT'] ?? 9600),
            'allocations' => $this->getAllocations(),
            'serverIp' => $this->resolveServerIp(),
        ];
    }

    public function readExtra(): array
    {
        $raw = $this->wings->read(self::EXTRA);
        if ($raw !== null) {
            $cleaned = self::sanitizeExtraYaml($raw, false);
            if ($cleaned !== $raw) {
                $this->backupAndWrite(self::EXTRA, $cleaned);
                $raw = $cleaned;
            }
        }
        $out = [
            'exists' => $raw !== null,
            'raw' => $raw ?? '',
            'treeOk' => false,
            'tree' => null,
            'useSteamAuth' => false,
            'maxPlayerCount' => 0,
            'enablePlugins' => [],
        ];
        if ($raw === null) {
            return $out;
        }

        if (preg_match('/^[ \t]*UseSteamAuth:\s*(true|false|1|0)/mi', $raw, $m)) {
            $out['useSteamAuth'] = in_array(strtolower($m[1]), ['true', '1'], true);
        }
        if (preg_match('/^[ \t]*MaxPlayerCount:\s*(\d+)/mi', $raw, $m)) {
            $out['maxPlayerCount'] = (int) $m[1];
        }
        if (preg_match_all('/^[ \t]*-[ \t]+([A-Za-z0-9_]+)\s*$/m', $raw, $m)) {
            $out['enablePlugins'] = $m[1];
        }

        if (! class_exists(Yaml::class)) {
            return $out;
        }
        // Custom YAML tags can't survive a round trip through JSON, so those files stay raw-only.
        $noComments = preg_replace('/#.*$/m', '', $raw) ?? $raw;
        if (preg_match('/(^|\s)!\w/m', $noComments)) {
            return $out;
        }
        try {
            $tree = Yaml::parse($raw, Yaml::PARSE_OBJECT_FOR_MAP);
            if (isset($tree->AiParams) && is_object($tree->AiParams)) {
                unset($tree->AiParams->Aggression, $tree->AiParams->Consistency);
            }
            $out['tree'] = $tree ?? new \stdClass;
            $out['treeOk'] = is_object($out['tree']);
            if ($out['treeOk']) {
                if (isset($tree->UseSteamAuth)) {
                    $out['useSteamAuth'] = (bool) $tree->UseSteamAuth;
                }
                if (isset($tree->MaxPlayerCount)) {
                    $out['maxPlayerCount'] = (int) $tree->MaxPlayerCount;
                }
                if (isset($tree->EnablePlugins) && is_array($tree->EnablePlugins)) {
                    $out['enablePlugins'] = array_values(array_filter(array_map('strval', $tree->EnablePlugins)));
                }
            }
        } catch (ParseException) {
        }

        return $out;
    }

    /**
     * Extracts and normalizes a unique list of car IDs from a string or array.
     * Supports semicolon and comma separation, trims whitespace/quotes,
     * strips empty values and invalid chars.
     *
     * @return list<string>
     */
    public static function normalizeCarList(mixed $input): array
    {
        if (is_array($input)) {
            $items = $input;
        } elseif (is_string($input)) {
            $items = preg_split('/[;,]/', $input) ?: [];
        } else {
            return [];
        }

        $clean = [];
        foreach ($items as $item) {
            $name = trim((string) $item, " \t\n\r\0\x0B\"'");
            if ($name !== '' && preg_match('/^[A-Za-z0-9 _.\-]+$/', $name)) {
                $clean[$name] = true;
            }
        }

        return array_keys($clean);
    }

    /** @return list<string> warnings */
    public function save(array $payload): array
    {
        $warnings = [];
        $oldServer = $this->wings->read(self::SERVER) ?? '';
        $oldParsed = Ini::parse($oldServer);
        $server = isset($payload['server']) ? $this->cleanServer($payload['server']) : $oldParsed;
        $server['SERVER'] = $server['SERVER'] ?? [];

        // Preserve ports from oldParsed if not provided or <= 0 in payload
        foreach (['UDP_PORT', 'TCP_PORT', 'HTTP_PORT'] as $portKey) {
            $val = (int) ($server['SERVER'][$portKey] ?? 0);
            if ($val <= 0 && isset($oldParsed['SERVER'][$portKey]) && (int) $oldParsed['SERVER'][$portKey] > 0) {
                $server['SERVER'][$portKey] = (string) (int) $oldParsed['SERVER'][$portKey];
            }
        }

        $this->resolveGamePorts($server);
        $httpPort = (int) ($server['SERVER']['HTTP_PORT'] ?? 0);
        if ($httpPort <= 0) {
            $httpPort = $this->resolveHttpPort($server);
            $server['SERVER']['HTTP_PORT'] = (string) $httpPort;
        }

        $weatherFixed = self::sanitizeWeatherSections($server);

        // Checksum configuration: default to disabled/ignored (DISABLE_CHECKSUMS=1)
        $disableChecksums = ($server['SERVER']['DISABLE_CHECKSUMS'] ?? '1') !== '0';
        $server['SERVER']['DISABLE_CHECKSUMS'] = $disableChecksums ? '1' : '0';

        $bypassTrackChecksums = ! empty($payload['bypassTrackChecksums'])
            || ($server['SERVER']['BYPASS_TRACK_CHECKSUMS'] ?? '0') === '1';
        $bypassCarChecksums = ! empty($payload['bypassCarChecksums'])
            || ($server['SERVER']['BYPASS_CAR_CHECKSUMS'] ?? '0') === '1';

        // Collect cars from entries/slots if provided
        $carsFromSlots = [];
        $slots = null;
        if (isset($payload['entries'])) {
            $slots = $this->cleanSlots($payload['entries']);
            $carsFromSlots = EntryList::models($slots);
        }

        // Collect cars specified in server_cfg.ini (payload or existing)
        $carsFromConfig = [];
        if (isset($server['SERVER']['CARS']) && $server['SERVER']['CARS'] !== '') {
            $carsFromConfig = self::normalizeCarList($server['SERVER']['CARS']);
        } elseif (isset($oldParsed['SERVER']['CARS'])) {
            $carsFromConfig = self::normalizeCarList($oldParsed['SERVER']['CARS']);
        }

        // Merge all unique cars from both sources, maintaining first-appearance order
        $allCars = array_values(array_unique(array_merge($carsFromConfig, $carsFromSlots)));

        if (! empty($allCars)) {
            $server['SERVER']['CARS'] = implode(';', $allCars);
        }

        $aiEnabled = isset($payload['aiEnabled']) ? (bool) $payload['aiEnabled'] : null;
        $useSteamAuth = isset($payload['useSteamAuth']) ? (bool) $payload['useSteamAuth'] : false;
        $maxPlayerCount = isset($payload['maxPlayerCount']) ? (int) $payload['maxPlayerCount'] : null;
        $plugins = isset($payload['plugins']) && is_array($payload['plugins'])
            ? array_values(array_unique(array_filter(array_map('trim', $payload['plugins']))))
            : null;

        // 1. SAVE cfg/entry_list.ini: ALWAYS write on every save
        if ($slots === null) {
            $existingEntries = $this->wings->read(self::ENTRIES);
            $parsedSlots = $existingEntries !== null ? EntryList::parse($existingEntries) : [];
            if (empty($parsedSlots) && ! empty($allCars)) {
                $slots = [];
                foreach ($allCars as $carId) {
                    $slots[] = [
                        'MODEL' => $carId,
                        'SKIN' => '',
                        'SPECTATOR_MODE' => '0',
                        'DRIVERNAME' => '',
                        'TEAM' => '',
                        'GUID' => '',
                        'BALLAST' => '0',
                        'RESTRICTOR' => '0',
                    ];
                }
            } else {
                $slots = $parsedSlots;
            }
        } else {
            // If slots is empty but we have multiple cars defined in CARS, auto-populate 1 slot per car
            if (empty($slots) && ! empty($allCars)) {
                $slots = [];
                foreach ($allCars as $carId) {
                    $slots[] = [
                        'MODEL' => $carId,
                        'SKIN' => '',
                        'SPECTATOR_MODE' => '0',
                        'DRIVERNAME' => '',
                        'TEAM' => '',
                        'GUID' => '',
                        'BALLAST' => '0',
                        'RESTRICTOR' => '0',
                    ];
                }
            }
        }

        // If AI is enabled and none of the slots have AI mode configured, auto-assign remaining slots to AI=auto
        if ($aiEnabled && count($slots) > 1) {
            $hasAi = false;
            foreach ($slots as $slot) {
                if (! empty($slot['AI'])) {
                    $hasAi = true;
                    break;
                }
            }
            if (! $hasAi) {
                for ($i = 1; $i < count($slots); $i++) {
                    $slots[$i]['AI'] = 'auto';
                }
            }
        }

        $this->backupAndWrite(self::ENTRIES, EntryList::dump($slots));
        if (! $slots) {
            $warnings[] = 'The entry list is empty, so nobody can join.';
        }

        $rainActive = false;
        if (isset($server['WEATHER_0']['GRAPHICS']) && preg_match('/_type=\d+/i', (string) $server['WEATHER_0']['GRAPHICS'])) {
            $rainActive = true;
        }
        if (isset($payload['csp']['RAIN_PREVIEW']['INTENSITY']) && (float) $payload['csp']['RAIN_PREVIEW']['INTENSITY'] > 0) {
            $rainActive = true;
        }
        if (! empty($payload['rainEnabled'])) {
            $rainActive = true;
        }

        $rainWithPhysics = $rainActive && (
            (isset($payload['csp']['RAIN_PREVIEW']['WITH_PHYSICS']) && $payload['csp']['RAIN_PREVIEW']['WITH_PHYSICS'] !== '0')
            || (isset($payload['rainWithPhysics']) && (bool) $payload['rainWithPhysics'])
            || ! isset($payload['csp']['RAIN_PREVIEW']['WITH_PHYSICS'])
        );

        if (isset($server['SERVER']['TRACK'])) {
            $trackStr = (string) $server['SERVER']['TRACK'];
            $cleanTrack = self::cleanTrackName($trackStr);
            // Crucial: ALWAYS write the clean track name to server_cfg.ini.
            // Prefixing TRACK with csp/... causes AssettoServer on Linux to look for /content/tracks/csp/<track>/ai/ and crash!
            $server['SERVER']['TRACK'] = $cleanTrack;
            $layout = (string) ($server['SERVER']['CONFIG_TRACK'] ?? '');
            $this->ensureTrackParams($cleanTrack);

            // If AI is enabled, ensure the track has a valid fast_lane.ai spline
            // If central ai/ folder is missing but a layout has an ai/ folder, sync it to central ai/
            // If track has NO AI splines anywhere, prevent AssettoServer startup crash by disabling EnableAi
            if ($aiEnabled) {
                $hasAi = $this->ensureTrackAiSpline($cleanTrack, $layout, $warnings);
                if (! $hasAi) {
                    $aiEnabled = false;
                    $warnings[] = "AI traffic was disabled because track '{$cleanTrack}' has no AI spline (fast_lane.ai). Place fast_lane.ai in content/tracks/{$cleanTrack}/ai/ to enable AI traffic.";
                } else {
                    $server['SERVER']['CONFIG_TRACK'] = $layout;
                }
            }

            // Restore surfaces.ini to stock [SURFACE_0] (never corrupt with [CSPFACE_0])
            // and optionally bypass track checksums if requested
            $this->revertTrackSurfaces($cleanTrack, $layout, $bypassTrackChecksums);
        }

        // Manage car checksum bypass if requested
        if (! empty($allCars)) {
            $this->manageCarChecksums($allCars, $bypassCarChecksums);
        }

        // 2. SAVE cfg/csp_extra_options.ini: ALWAYS write on every save
        $cleanCsp = [];
        if (isset($payload['csp']) && is_array($payload['csp'])) {
            $cleanCsp = $this->cleanServer($payload['csp']);
        } else {
            $existingCsp = Ini::parse($this->wings->read(self::CSP_OPTIONS) ?? '');
            $cleanCsp = $this->cleanServer($existingCsp);
        }
        if ($rainActive && empty($cleanCsp['RAIN_PREVIEW'])) {
            $cleanCsp['RAIN_PREVIEW'] = [
                'INTENSITY' => '1.0',
                'REQUIRED' => '1',
                'WITH_PHYSICS' => $rainWithPhysics ? '1' : '0',
            ];
        }
        $this->backupAndWrite(self::CSP_OPTIONS, Ini::dump($cleanCsp));

        // 3. Encoded $CSP0: payload in cfg/welcome.txt & cfg/cm_welcome.txt (Vanilla Kunos acServer - Option B)
        $welcomeText = isset($payload['welcomeText']) && is_string($payload['welcomeText'])
            ? trim($payload['welcomeText'])
            : '';
        if ($welcomeText === '') {
            $configuredWelcome = isset($server['SERVER']['WELCOME_MESSAGE']) ? trim((string) $server['SERVER']['WELCOME_MESSAGE']) : '';
            $oldWelcome = ($configuredWelcome !== '' ? $this->wings->read($configuredWelcome) : null)
                ?? $this->wings->read(self::CM_WELCOME)
                ?? $this->wings->read(self::WELCOME)
                ?? '';
            $oldDecoded = CspPayload::decode($oldWelcome);
            $welcomeText = $oldDecoded['visibleText'] ?: 'Welcome to the server!';
        }

        // Custom Shaders Patch (CSP) has a built-in parser that reads the exact phrase:
        // "For testing, rain is active with intensity N%." directly from the welcome message file.
        if ($rainActive) {
            $intensity = isset($cleanCsp['RAIN_PREVIEW']['INTENSITY']) ? (float) $cleanCsp['RAIN_PREVIEW']['INTENSITY'] : 1.0;
            $percent = max(1, min(100, (int) round($intensity * 100)));
            $triggerPhrase = "For testing, rain is active with intensity {$percent}%.";

            if (preg_match('/For testing, rain is active with intensity \d+%\./i', $welcomeText)) {
                $welcomeText = preg_replace('/For testing, rain is active with intensity \d+%\./i', $triggerPhrase, $welcomeText);
            } else {
                $welcomeText = rtrim($welcomeText) . ($welcomeText !== '' ? "\n" : '') . $triggerPhrase;
            }
        } else {
            // Remove the test rain trigger phrase if rain is disabled
            if (preg_match('/(?:\r?\n)?For testing, rain is active with intensity \d+%\./i', $welcomeText)) {
                $welcomeText = trim(preg_replace('/(?:\r?\n)?For testing, rain is active with intensity \d+%\./i', '', $welcomeText));
                if ($welcomeText === '') {
                    $welcomeText = 'Welcome to the server!';
                }
            }
        }

        $cspIni = ! empty($cleanCsp) ? Ini::dump($cleanCsp) : '';
        $finalWelcome = ($rainActive && $cspIni !== '')
            ? CspPayload::encode($welcomeText, $cspIni)
            : ($welcomeText . "\n");

        // Write to BOTH cfg/welcome.txt AND cfg/cm_welcome.txt so Content Manager presets,
        // acServer default paths, and custom server_cfg.ini entries always find the identical valid file.
        $this->backupAndWrite(self::WELCOME, $finalWelcome);
        $this->backupAndWrite(self::CM_WELCOME, $finalWelcome);

        // Ensure WELCOME_MESSAGE in server_cfg.ini points to cfg/cm_welcome.txt (or kept if user specified cfg/welcome.txt)
        $currentWelcome = trim((string) ($server['SERVER']['WELCOME_MESSAGE'] ?? ''));
        if ($currentWelcome === '' || ($currentWelcome !== self::WELCOME && $currentWelcome !== self::CM_WELCOME)) {
            $server['SERVER']['WELCOME_MESSAGE'] = self::CM_WELCOME;
        }

        $freeroam = isset($payload['freeroam']) ? (bool) $payload['freeroam'] : null;
        if ($freeroam === true) {
            $server['PRACTICE'] = array_merge($server['PRACTICE'] ?? [], [
                'NAME' => 'Freeroam',
                'TIME' => '9999',
                'IS_OPEN' => '1',
            ]);
            $server['SERVER']['PICKUP_MODE_ENABLED'] = '1';
        }

        // 4. SAVE cfg/server_cfg.ini: ALWAYS write on every save!
        $this->backupAndWrite(self::SERVER, Ini::dump($server), $oldServer);

        // 5. SAVE cfg/extra_cfg.yml: ALWAYS write on every save!
        if (isset($payload['extra']) && is_array($payload['extra'])) {
            $this->saveExtra($payload['extra'], $disableChecksums, $rainActive, $aiEnabled, $useSteamAuth, $maxPlayerCount, $plugins);
        } else {
            $existingExtra = $this->readExtra();
            $extraPayload = [
                'mode' => $existingExtra['treeOk'] ? 'tree' : 'raw',
                'raw' => $existingExtra['raw'],
                'treeJson' => json_encode($existingExtra['tree']),
            ];
            $this->saveExtra($extraPayload, $disableChecksums, $rainActive, $aiEnabled, $useSteamAuth, $maxPlayerCount, $plugins);
        }

        $this->syncDatabaseServerVariables($server);

        return $warnings;
    }

    /**
     * Changes only the grid: entry_list.ini and the CARS= line of server_cfg.ini. Everything else in the files stays as it is.
     *
     * @param  callable(list<array<string, string>>): list<array<string, string>>  $change
     * @return array{slots:list<array<string, string>>,warnings:list<string>}
     */
    public function updateGrid(callable $change): array
    {
        $rawServer = $this->wings->read(self::SERVER);
        if ($rawServer === null) {
            throw new \RuntimeException('cfg/server_cfg.ini was not found on the server.');
        }
        $rawEntries = $this->wings->read(self::ENTRIES);
        $old = EntryList::parse($rawEntries ?? '');
        $slots = $this->cleanSlots($change($old));
        if ($slots === []) {
            throw new \RuntimeException('That would leave the grid empty, and the server cannot start without cars. Add another car to the grid first.');
        }

        $config = Ini::parse($rawServer)['SERVER'] ?? [];
        $before = EntryList::models($old);
        $after = EntryList::models($slots);
        // Cars that are allowed without having a slot stay allowed; cars that just lost their last slot do not.
        $cars = array_values(array_unique([...array_diff(self::normalizeCarList($config['CARS'] ?? ''), array_diff($before, $after)), ...$after]));
        $newServer = self::replaceServerValue($rawServer, 'CARS', implode(';', $cars));

        $this->backupAndWrite(self::ENTRIES, EntryList::dump($slots), $rawEntries ?? '');
        if ($newServer !== $rawServer) {
            try {
                $this->backupAndWrite(self::SERVER, $newServer, $rawServer);
            } catch (\Throwable $e) {
                // Both files must agree, so undo the entry list before reporting the failure.
                $this->wings->write(self::ENTRIES, $rawEntries ?? '');
                throw $e;
            }
        }

        $warnings = [];
        $added = array_values(array_diff($after, $before));
        if ($added && ($config['BYPASS_CAR_CHECKSUMS'] ?? '0') === '1') {
            try {
                $this->manageCarChecksums($added, true);
            } catch (\Throwable $e) {
                report($e);   // the grid itself is saved
                $warnings[] = 'The car data of the new cars could not be hidden. Save the Setup page to try again.';
            }
        }
        if ((int) ($config['MAX_CLIENTS'] ?? 0) > count($slots)) {
            $warnings[] = 'Max players (' . (int) $config['MAX_CLIENTS'] . ') is more than the number of grid slots (' . count($slots) . ').';
        }

        return ['slots' => $slots, 'warnings' => $warnings];
    }

    /** Sets one key in the [SERVER] section of raw ini text, leaving every other line alone. */
    private static function replaceServerValue(string $raw, string $key, string $value): string
    {
        $lines = explode("\n", $raw);
        $header = null;
        foreach ($lines as $i => $line) {
            $t = trim($line);
            $end = str_ends_with($line, "\r") ? "\r" : '';
            if (preg_match('/^\[(.+)\]$/', $t, $m)) {
                if ($header !== null) {
                    break;
                }
                $header = trim($m[1]) === 'SERVER' ? $i : null;
            } elseif ($header !== null && preg_match('/^' . preg_quote($key, '/') . '\s*=/', $t)) {
                $lines[$i] = $key . '=' . $value . $end;

                return implode("\n", $lines);
            }
        }
        if ($header === null) {
            throw new \RuntimeException('cfg/server_cfg.ini has no [SERVER] section.');
        }
        array_splice($lines, $header + 1, 0, [$key . '=' . $value . (str_ends_with($lines[$header], "\r") ? "\r" : '')]);

        return implode("\n", $lines);
    }

    /**
     * Sanitizes [WEATHER_X] sections in server_cfg.ini to prevent fatal NullReferenceExceptions
     * in AssettoServer (AssettoServer.Server.Weather.WeatherManager.SetWeatherConfiguration).
     * AssettoServer requires every [WEATHER_X] section to have a non-empty GRAPHICS= property.
     */
    public static function sanitizeWeatherSections(array &$server): bool
    {
        $modified = false;

        // 1. Ensure at least WEATHER_0 exists
        if (! isset($server['WEATHER_0']) || ! is_array($server['WEATHER_0'])) {
            $server['WEATHER_0'] = [];
            $modified = true;
        }

        // 2. Validate and clean all WEATHER_i sections
        foreach ($server as $section => &$pairs) {
            if (! preg_match('/^WEATHER_(\d+)$/i', (string) $section, $m) || ! is_array($pairs)) {
                continue;
            }
            $idx = (int) $m[1];

            // Normalize lowercase or mis-cased keys
            foreach ($pairs as $k => $v) {
                $upper = strtoupper((string) $k);
                if ($upper !== $k) {
                    $pairs[$upper] = $v;
                    unset($pairs[$k]);
                    $modified = true;
                }
            }

            // If an extra weather section (WEATHER_1+) is completely empty, prune it to prevent uninitialized WeatherFxParams
            if ($idx > 0 && empty(array_filter($pairs, fn($v) => trim((string) $v) !== ''))) {
                unset($server[$section]);
                $modified = true;
                continue;
            }

            // Ensure GRAPHICS is non-empty (AssettoServer crashes with NullReferenceException if GRAPHICS is empty or missing)
            if (! isset($pairs['GRAPHICS']) || trim((string) $pairs['GRAPHICS']) === '') {
                $pairs['GRAPHICS'] = '3_clear';
                $modified = true;
            }

            // Ensure baseline numeric weather parameters are present
            $defaults = [
                'BASE_TEMPERATURE_AMBIENT' => '20',
                'BASE_TEMPERATURE_ROAD' => '10',
                'VARIATION_AMBIENT' => '1',
                'VARIATION_ROAD' => '1',
                'WIND_BASE_SPEED_MIN' => '0',
                'WIND_BASE_SPEED_MAX' => '0',
                'WIND_BASE_DIRECTION' => '0',
                'WIND_VARIATION_DIRECTION' => '0',
            ];

            foreach ($defaults as $dk => $dv) {
                if (! isset($pairs[$dk]) || trim((string) $pairs[$dk]) === '') {
                    $pairs[$dk] = $dv;
                    $modified = true;
                }
            }
        }
        unset($pairs);

        return $modified;
    }

    /**
     * Sanitizes extra_cfg.yml to avoid YAML parsing crashes in AssettoServer.
     * Fixes bare "EnablePlugins:" with no sequence items and ensures top-level
     * IgnoreConfigurationErrors has MissingCarChecksums and MissingTrackParams.
     */
    public static function sanitizeExtraYaml(string $raw, bool $disableChecksums = true, bool $useSteamAuth = false): string
    {
        // Fix Mistake: Remove invalid properties under AiParams (Aggression, Consistency) that cause AssettoServer YamlDotNet deserialization to crash
        $raw = preg_replace('/^[ \t]*(?:Aggression|Consistency):[ \t]*[^\r\n]*\r?\n?/mi', '', $raw);

        // Ensure UseSteamAuth: false is present or updated (AssettoServer setting for Steam ticket authentication)
        if (preg_match('/^[ \t]*UseSteamAuth:\s*(?:true|false|1|0)/mi', $raw)) {
            $raw = preg_replace('/^([ \t]*UseSteamAuth:\s*).+$/mi', '$1' . ($useSteamAuth ? 'true' : 'false'), $raw);
        } else {
            $raw = "UseSteamAuth: " . ($useSteamAuth ? 'true' : 'false') . "\n" . $raw;
        }

        // Fix Mistake 1: Convert any empty inline mapping "{}" to "[]" (prevents Expected SequenceStart got MappingStart)
        $raw = preg_replace('/^([ \t]*[A-Za-z0-9_]+):\s*\{\s*\}\s*$/m', '$1: []', $raw);

        // Fix Mistake 2: "EnablePlugins:\n  PluginName: true" -> "EnablePlugins:\n  - PluginName"
        if (preg_match('/^EnablePlugins:[ \t]*(?:\r?\n)((?:[ \t]+[A-Za-z0-9_]+:[ \t]*(?:true|false|1|0)[ \t]*(?:\r?\n|$))+)/m', $raw, $m)) {
            $lines = preg_split('/\r?\n/', trim($m[1]));
            $list = "EnablePlugins:\n";
            $count = 0;
            foreach ($lines as $line) {
                if (preg_match('/^([A-Za-z0-9_]+):\s*(?:true|1)\s*$/i', trim($line), $lm)) {
                    $list .= "  - " . $lm[1] . "\n";
                    $count++;
                }
            }
            if ($count === 0) {
                $list = "EnablePlugins: []\n";
            }
            $raw = str_replace($m[0], $list, $raw);
        }

        // Fix Mistake 2b: Trailing colon on list items like "  - PluginName:" -> "  - PluginName"
        $raw = preg_replace('/^([ \t]*-[ \t]+[A-Za-z0-9_]+):[ \t]*$/m', '$1', $raw);

        // Fix bare "EnablePlugins:" with no list items (causes 'Expected SequenceStart, got MappingStart' in AssettoServer)
        $raw = preg_replace('/^EnablePlugins:\s*$(?!\s*\r?\n\s*-)/m', "EnablePlugins: []", $raw);

        // If IgnoreConfigurationErrors is indented under another key, un-indent it to top-level
        $raw = preg_replace('/^[ \t]+(IgnoreConfigurationErrors:\s*)$/m', '$1', $raw);

        if (preg_match('/^IgnoreConfigurationErrors:\s*$/m', $raw)) {
            if ($disableChecksums) {
                if (preg_match('/^[ \t]*MissingCarChecksums:\s*(?:true|false|1|0)/mi', $raw)) {
                    $raw = preg_replace('/^([ \t]*MissingCarChecksums:\s*).+$/mi', '${1}true', $raw);
                } else {
                    $raw = preg_replace('/^(IgnoreConfigurationErrors:\s*)$/m', "$1\n  MissingCarChecksums: true", $raw, 1);
                }

                if (preg_match('/^[ \t]*MissingTrackParams:\s*(?:true|false|1|0)/mi', $raw)) {
                    $raw = preg_replace('/^([ \t]*MissingTrackParams:\s*).+$/mi', '${1}true', $raw);
                } else {
                    $raw = preg_replace('/^(IgnoreConfigurationErrors:\s*)$/m', "$1\n  MissingTrackParams: true", $raw, 1);
                }

                if (preg_match('/^[ \t]*WrongServerDetails:\s*(?:true|false|1|0)/mi', $raw)) {
                    $raw = preg_replace('/^([ \t]*WrongServerDetails:\s*).+$/mi', '${1}true', $raw);
                } else {
                    $raw = preg_replace('/^(IgnoreConfigurationErrors:\s*)$/m', "$1\n  WrongServerDetails: true", $raw, 1);
                }
            }
            if (! $useSteamAuth) {
                if (preg_match('/^[ \t]*UnsafeAdminWhitelist:\s*(?:true|false|1|0)/mi', $raw)) {
                    $raw = preg_replace('/^([ \t]*UnsafeAdminWhitelist:\s*).+$/mi', '${1}true', $raw);
                } else {
                    $raw = preg_replace('/^(IgnoreConfigurationErrors:\s*)$/m', "$1\n  UnsafeAdminWhitelist: true", $raw, 1);
                }
            }
        } else {
            $lines = [];
            if ($disableChecksums) {
                $lines[] = '  MissingCarChecksums: true';
                $lines[] = '  MissingTrackParams: true';
                $lines[] = '  WrongServerDetails: true';
            }
            if (! $useSteamAuth) {
                $lines[] = '  UnsafeAdminWhitelist: true';
            }
            if (! empty($lines)) {
                $raw = rtrim($raw) . "\n\nIgnoreConfigurationErrors:\n" . implode("\n", $lines) . "\n";
            }
        }

        return $raw;
    }

    private function saveExtra(
        array $extra,
        bool $disableChecksums = true,
        bool $rainActive = false,
        ?bool $aiEnabled = null,
        ?bool $useSteamAuth = null,
        ?int $maxPlayerCount = null,
        ?array $plugins = null
    ): void {
        $hasYaml = class_exists(Yaml::class);
        $mode = $extra['mode'] ?? 'raw';
        if ($mode !== 'raw' && ! $hasYaml) {
            $mode = 'raw';
        }

        if ($mode === 'raw') {
            $text = (string) ($extra['raw'] ?? '');
            if ($useSteamAuth !== null) {
                if (preg_match('/^[ \t]*UseSteamAuth:\s*(true|false|1|0)/mi', $text)) {
                    $text = preg_replace('/^[ \t]*UseSteamAuth:\s*(true|false|1|0)/mi', 'UseSteamAuth: ' . ($useSteamAuth ? 'true' : 'false'), $text);
                } else {
                    $text = "UseSteamAuth: " . ($useSteamAuth ? 'true' : 'false') . "\n" . $text;
                }
            }
            if ($maxPlayerCount !== null) {
                if (preg_match('/^[ \t]*MaxPlayerCount:\s*\d+/mi', $text)) {
                    $text = preg_replace('/^[ \t]*MaxPlayerCount:\s*\d+/mi', 'MaxPlayerCount: ' . $maxPlayerCount, $text);
                } else {
                    $text = "MaxPlayerCount: " . $maxPlayerCount . "\n" . $text;
                }
            }
            if ($plugins !== null) {
                $pList = empty($plugins) ? "EnablePlugins: []\n" : "EnablePlugins:\n" . implode("\n", array_map(fn ($p) => "  - " . trim($p), $plugins)) . "\n";
                if (preg_match('/^EnablePlugins:\s*(?:\[\]|(?:\r?\n[ \t]*-[^\r\n]+)+)/m', $text)) {
                    $text = preg_replace('/^EnablePlugins:\s*(?:\[\]|(?:\r?\n[ \t]*-[^\r\n]+)+)/m', rtrim($pList), $text);
                } elseif (preg_match('/^EnablePlugins:\s*$/m', $text)) {
                    $text = preg_replace('/^EnablePlugins:\s*$/m', rtrim($pList), $text);
                } else {
                    $text = rtrim($pList) . "\n" . $text;
                }
            }
            if ($rainActive && ! preg_match('/^[ \t]*EnableWeatherFx:\s*true/mi', $text)) {
                if (preg_match('/^[ \t]*EnableWeatherFx:\s*false/mi', $text)) {
                    $text = preg_replace('/^[ \t]*EnableWeatherFx:\s*false/mi', 'EnableWeatherFx: true', $text);
                } else {
                    $text = "EnableWeatherFx: true\n" . $text;
                }
            }
            if ($aiEnabled !== null) {
                if (preg_match('/^[ \t]*EnableAi:\s*(true|false|1|0)/mi', $text)) {
                    $text = preg_replace('/^[ \t]*EnableAi:\s*(true|false|1|0)/mi', 'EnableAi: ' . ($aiEnabled ? 'true' : 'false'), $text);
                } else {
                    $text = "EnableAi: " . ($aiEnabled ? 'true' : 'false') . "\n" . $text;
                }
            }
            $text = self::sanitizeExtraYaml($text, $disableChecksums, $useSteamAuth ?? false);
            if ($hasYaml) {
                try {
                    Yaml::parse($text, Yaml::PARSE_CUSTOM_TAGS);
                } catch (ParseException $e) {
                    throw new \InvalidArgumentException('extra_cfg.yml is not valid YAML: ' . $e->getMessage());
                }
            }
        } else {
            $tree = json_decode((string) ($extra['treeJson'] ?? ''), false);
            if (! is_object($tree)) {
                throw new \InvalidArgumentException('Invalid extra_cfg.yml data.');
            }
            if (isset($tree->AiParams) && is_object($tree->AiParams)) {
                unset($tree->AiParams->Aggression, $tree->AiParams->Consistency);
            }
            if ($useSteamAuth !== null) {
                $tree->UseSteamAuth = (bool) $useSteamAuth;
            } elseif (! isset($tree->UseSteamAuth)) {
                $tree->UseSteamAuth = false;
            }
            if ($maxPlayerCount !== null) {
                $tree->MaxPlayerCount = (int) $maxPlayerCount;
            }
            if ($plugins !== null) {
                $tree->EnablePlugins = array_values($plugins);
            } elseif (isset($tree->EnablePlugins) && ! is_array($tree->EnablePlugins)) {
                $tree->EnablePlugins = [];
            }
            if ($rainActive) {
                $tree->EnableWeatherFx = true;
            }
            if ($aiEnabled !== null) {
                $tree->EnableAi = $aiEnabled;
            }
            if (! isset($tree->IgnoreConfigurationErrors) || ! is_object($tree->IgnoreConfigurationErrors)) {
                $tree->IgnoreConfigurationErrors = new \stdClass();
            }
            if ($disableChecksums) {
                $tree->IgnoreConfigurationErrors->MissingCarChecksums = true;
                $tree->IgnoreConfigurationErrors->MissingTrackParams = true;
                $tree->IgnoreConfigurationErrors->WrongServerDetails = true;
            }
            if (! ($useSteamAuth ?? false)) {
                $tree->IgnoreConfigurationErrors->UnsafeAdminWhitelist = true;
            }
            $text = Yaml::dump($tree, 10, 2, Yaml::DUMP_OBJECT_AS_MAP | Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK);
            $text = self::sanitizeExtraYaml($text, $disableChecksums, $useSteamAuth ?? false);
        }
        if (strlen($text) > 2_000_000) {
            throw new \InvalidArgumentException('extra_cfg.yml is too large.');
        }
        $this->backupAndWrite(self::EXTRA, $text);
    }

    private function ensureAiEnabled(
        bool $enable = true,
        bool $useSteamAuth = false,
        ?int $maxPlayerCount = null,
        ?array $plugins = null
    ): void {
        $raw = $this->wings->read(self::EXTRA);
        $mpcLine = ($maxPlayerCount !== null && $maxPlayerCount > 0) ? "MaxPlayerCount: $maxPlayerCount\n" : "";
        $pluginsBlock = "EnablePlugins: []\n";
        if (! empty($plugins)) {
            $pluginsBlock = "EnablePlugins:\n" . implode("\n", array_map(fn ($p) => "  - " . trim($p), $plugins)) . "\n";
        }
        if ($raw === null) {
            if ($enable) {
                $initial = "EnableAi: true\nUseSteamAuth: false\n{$mpcLine}\nAiParams:\n  MaxAiTargetCount: 150\n  AiPerPlayerTargetCount: 10\n  PlayerRadiusMeters: 1200\n  PlayerPositionOffsetMeters: 100\n  PlayerAfkTimeoutSeconds: 120\n  MinAiSafetyDistanceMeters: 12\n  MaxAiSafetyDistanceMeters: 18\n  MinSpawnDistancePoints: 20\n  MaxSpawnDistancePoints: 400\n  TwoWayTraffic: false\n  MaxPlayerDistanceToAiSplineMeters: 200\n  SplineHeightOffsetMeters: 0.05\n  MaxSpeedKph: 350\n  RightLaneOffsetKph: 0\n  MaxSpeedVariationPercent: 0.05\n\n{$pluginsBlock}\nIgnoreConfigurationErrors:\n  MissingCarChecksums: true\n  MissingTrackParams: true\n  UnsafeAdminWhitelist: true\n";
                $this->backupAndWrite(self::EXTRA, $initial);
            }
            return;
        }

        $updated = self::sanitizeExtraYaml($raw, true, $useSteamAuth);

        if (preg_match('/^[ \t]*EnableAi:\s*(true|false|1|0)/mi', $updated)) {
            $updated = preg_replace('/^([ \t]*EnableAi:\s*).+$/mi', '$1' . ($enable ? 'true' : 'false'), $updated);
        } else {
            $updated = "EnableAi: " . ($enable ? 'true' : 'false') . "\n" . $updated;
        }

        if ($maxPlayerCount !== null) {
            if (preg_match('/^[ \t]*MaxPlayerCount:\s*\d+/mi', $updated)) {
                $updated = preg_replace('/^([ \t]*MaxPlayerCount:\s*)\d+/mi', '$1' . $maxPlayerCount, $updated);
            } else {
                $updated = "MaxPlayerCount: " . $maxPlayerCount . "\n" . $updated;
            }
        }

        if ($plugins !== null) {
            if (preg_match('/^EnablePlugins:\s*(?:\[\]|(?:\r?\n[ \t]*-[^\r\n]+)+)/m', $updated)) {
                $updated = preg_replace('/^EnablePlugins:\s*(?:\[\]|(?:\r?\n[ \t]*-[^\r\n]+)+)/m', rtrim($pluginsBlock), $updated);
            } elseif (preg_match('/^EnablePlugins:\s*$/m', $updated)) {
                $updated = preg_replace('/^EnablePlugins:\s*$/m', rtrim($pluginsBlock), $updated);
            }
        }

        if ($updated !== $raw) {
            $this->backupAndWrite(self::EXTRA, $updated);
        }
    }

    private function ensureWeatherFx(bool $enable = true): void
    {
        $raw = $this->wings->read(self::EXTRA);
        if ($raw === null) {
            return;
        }

        if (preg_match('/^[ \t]*EnableWeatherFx:\s*(true|false|1|0)/mi', $raw)) {
            $updated = preg_replace('/^([ \t]*EnableWeatherFx:\s*).+$/mi', '$1' . ($enable ? 'true' : 'false'), $raw);
        } else {
            $updated = "EnableWeatherFx: " . ($enable ? 'true' : 'false') . "\n" . $raw;
        }

        if ($updated !== $raw) {
            $this->backupAndWrite(self::EXTRA, $updated);
        }
    }

    private function ensureDisableChecksums(bool $disable = true): void
    {
        $raw = $this->wings->read(self::EXTRA);
        if ($raw === null) {
            if ($disable) {
                $initial = "EnablePlugins: []\n\nIgnoreConfigurationErrors:\n  MissingCarChecksums: true\n  MissingTrackParams: true\n  WrongServerDetails: true\n  UnsafeAdminWhitelist: true\n";
                $this->backupAndWrite(self::EXTRA, $initial);
            }
            return;
        }

        $noComments = preg_replace('/#.*$/m', '', $raw) ?? $raw;
        if (preg_match('/(^|\s)!\w/m', $noComments) || ! class_exists(Yaml::class)) {
            $updated = self::sanitizeExtraYaml($raw, $disable);
            if ($updated !== $raw) {
                $this->backupAndWrite(self::EXTRA, $updated);
            }
            return;
        }

        try {
            $parsed = Yaml::parse($raw, Yaml::PARSE_OBJECT_FOR_MAP);
            if (! is_object($parsed)) {
                $parsed = new \stdClass();
            }
            if (isset($parsed->AiParams) && is_object($parsed->AiParams)) {
                unset($parsed->AiParams->Aggression, $parsed->AiParams->Consistency);
            }
            if (isset($parsed->EnablePlugins) && ! is_array($parsed->EnablePlugins)) {
                $parsed->EnablePlugins = [];
            }
            if (! isset($parsed->IgnoreConfigurationErrors) || ! is_object($parsed->IgnoreConfigurationErrors)) {
                $parsed->IgnoreConfigurationErrors = new \stdClass();
            }
            $parsed->IgnoreConfigurationErrors->MissingCarChecksums = $disable;
            if ($disable) {
                $parsed->IgnoreConfigurationErrors->MissingTrackParams = true;
                $parsed->IgnoreConfigurationErrors->WrongServerDetails = true;
            }
            $text = Yaml::dump($parsed, 10, 2, Yaml::DUMP_OBJECT_AS_MAP | Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK);
            $text = self::sanitizeExtraYaml($text, $disable);
            $this->backupAndWrite(self::EXTRA, $text);
        } catch (ParseException) {
            $updated = self::sanitizeExtraYaml($raw, $disable);
            if ($updated !== $raw) {
                $this->backupAndWrite(self::EXTRA, $updated);
            }
        }
    }

    public static function cleanTrackName(string $track): string
    {
        $track = trim(trim($track), '/\\');
        if (preg_match('#(?:^|/)\.\./(.+)$#', $track, $m)) {
            return trim($m[1], '/\\');
        }
        if (preg_match('#^csp/(.+)$#', $track, $m)) {
            return trim($m[1], '/\\');
        }

        return $track;
    }

    /**
     * Verifies that the track has at least one AI spline file.
     * If central content/tracks/<track>/ai is missing but a layout has an ai folder,
     * copies the layout's AI spline to central ai/ so AssettoServer's AiSplineLocator finds it,
     * and auto-sets $layout if it was empty.
     */
    public function ensureTrackAiSpline(string $track, string &$layout = '', array &$warnings = []): bool
    {
        $track = self::cleanTrackName($track);
        if ($track === '') {
            return false;
        }

        $validSplines = ['fast_lane.ai', 'fast_lane.aip', 'ideal_line.ai', 'pit_lane.ai'];

        // 1. Check central ai folder: content/tracks/$track/ai
        $centralFiles = $this->wings->list("content/tracks/$track/ai");
        $centralHasSpline = false;
        foreach ($centralFiles as $f) {
            if (WingsClient::isFile($f)) {
                $name = strtolower((string) ($f['name'] ?? ''));
                if (in_array($name, $validSplines, true)) {
                    $centralHasSpline = true;
                    break;
                }
            }
        }

        // 2. Check layout-specific ai folder if layout is configured: content/tracks/$track/$layout/ai
        if ($layout !== '') {
            $layoutFiles = $this->wings->list("content/tracks/$track/$layout/ai");
            foreach ($layoutFiles as $f) {
                if (WingsClient::isFile($f)) {
                    $name = strtolower((string) ($f['name'] ?? ''));
                    if (in_array($name, $validSplines, true)) {
                        // Also make sure central ai/ folder has a copy so AssettoServer finds it
                        // even if AssettoServer falls back or checks central ai/
                        if (! $centralHasSpline) {
                            $splineContent = $this->wings->read("content/tracks/$track/$layout/ai/" . $f['name'], 20_000_000);
                            if ($splineContent !== null) {
                                $this->wings->createDirectory("content/tracks/$track", "ai");
                                $this->wings->write("content/tracks/$track/ai/" . $f['name'], $splineContent);
                                $centralHasSpline = true;
                                $warnings[] = "Synced AI spline from layout '{$layout}/ai' to central 'ai/' folder.";
                            }
                        }
                        return true;
                    }
                }
            }

            // Also check central layout subfolder: content/tracks/$track/ai/$layout
            $centralSubFiles = $this->wings->list("content/tracks/$track/ai/$layout");
            foreach ($centralSubFiles as $f) {
                if (WingsClient::isFile($f)) {
                    $name = strtolower((string) ($f['name'] ?? ''));
                    if (in_array($name, $validSplines, true)) {
                        if (! $centralHasSpline) {
                            $splineContent = $this->wings->read("content/tracks/$track/ai/$layout/" . $f['name'], 20_000_000);
                            if ($splineContent !== null) {
                                $this->wings->createDirectory("content/tracks/$track", "ai");
                                $this->wings->write("content/tracks/$track/ai/" . $f['name'], $splineContent);
                                $centralHasSpline = true;
                                $warnings[] = "Synced AI spline from ai/{$layout}/ to central 'ai/' folder.";
                            }
                        }
                        return true;
                    }
                }
            }
        }

        if ($centralHasSpline) {
            return true;
        }

        // 3. Central ai/ is missing or empty!
        // Search ALL directories in content/tracks/$track to find which layout has the ai/ folder
        $trackDirs = $this->wings->dirs("content/tracks/$track");
        $ignored = ['ui', 'ai', 'data', 'skins', 'extension', 'extensions', 'texture', 'textures', 'animations', 'sfx', 'materials'];

        foreach ($trackDirs as $dir) {
            if (in_array(strtolower($dir), $ignored, true)) {
                continue;
            }

            $dirFiles = $this->wings->list("content/tracks/$track/$dir/ai");
            foreach ($dirFiles as $f) {
                if (WingsClient::isFile($f)) {
                    $name = strtolower((string) ($f['name'] ?? ''));
                    if (in_array($name, $validSplines, true)) {
                        $splineContent = $this->wings->read("content/tracks/$track/$dir/ai/" . $f['name'], 20_000_000);
                        if ($splineContent !== null) {
                            $this->wings->createDirectory("content/tracks/$track", "ai");
                            $this->wings->write("content/tracks/$track/ai/" . $f['name'], $splineContent);
                            if ($layout === '') {
                                $layout = $dir;
                                $warnings[] = "Auto-configured track layout to '{$dir}' where AI traffic splines were found.";
                            }
                            $warnings[] = "Copied AI spline '{$f['name']}' from layout '{$dir}' to central ai/ folder so AssettoServer can load traffic.";
                            return true;
                        }
                    }
                }
            }
        }

        // 4. Check if central ai folder exists but splines are inside a subfolder: content/tracks/$track/ai/<subDir>/
        $aiSubDirs = $this->wings->dirs("content/tracks/$track/ai");
        foreach ($aiSubDirs as $subDir) {
            $subFiles = $this->wings->list("content/tracks/$track/ai/$subDir");
            foreach ($subFiles as $f) {
                if (WingsClient::isFile($f)) {
                    $name = strtolower((string) ($f['name'] ?? ''));
                    if (in_array($name, $validSplines, true)) {
                        $splineContent = $this->wings->read("content/tracks/$track/ai/$subDir/" . $f['name'], 20_000_000);
                        if ($splineContent !== null) {
                            $this->wings->createDirectory("content/tracks/$track", "ai");
                            $this->wings->write("content/tracks/$track/ai/" . $f['name'], $splineContent);
                            if ($layout === '') {
                                $layout = $subDir;
                                $warnings[] = "Auto-configured track layout to '{$subDir}'.";
                            }
                            $warnings[] = "Copied AI spline '{$f['name']}' from layout ai/{$subDir}/ to central ai/ folder so AssettoServer can load traffic.";
                            return true;
                        }
                    }
                }
            }
        }

        return false;
    }

    /**
     * Ensures track surfaces.ini files maintain stock [SURFACE_0] headers and never mutate into [CSPFACE_0],
     * which causes connecting game clients to fail track checksum verification.
     * Restores stock surfaces.ini from .bak if available.
     * If $bypassTrackChecksum is true, renames surfaces.ini to surfaces.ini.disabled so AssettoServer
     * initializes 0 track checksums, bypassing track checksum checking entirely.
     */
    public function revertTrackSurfaces(string $track, string $layout = '', bool $bypassTrackChecksum = false): void
    {
        $track = self::cleanTrackName($track);
        if ($track === '') {
            return;
        }

        $candidates = [
            "content/tracks/$track/data/surfaces.ini",
            "content/tracks/csp/$track/data/surfaces.ini",
        ];
        if ($layout !== '') {
            $candidates[] = "content/tracks/$track/$layout/data/surfaces.ini";
            $candidates[] = "content/tracks/csp/$track/$layout/data/surfaces.ini";
        }

        try {
            $trackDirs = $this->wings->dirs("content/tracks/$track");
            foreach ($trackDirs as $dir) {
                if (! in_array(strtolower($dir), ['ui', 'ai', 'skins', 'extension', 'extensions', 'texture', 'textures', 'animations', 'sfx', 'materials'], true)) {
                    $candidates[] = "content/tracks/$track/$dir/data/surfaces.ini";
                }
            }
        } catch (\Throwable) {
        }

        $candidates = array_values(array_unique($candidates));

        foreach ($candidates as $file) {
            $disabledFile = $file . '.disabled';

            if ($bypassTrackChecksum) {
                // If bypassing track checksum: rename surfaces.ini to surfaces.ini.disabled so AssettoServer initializes 0 track checksums
                $raw = $this->wings->read($file);
                if ($raw !== null) {
                    $this->wings->write($disabledFile, $raw);
                    try {
                        $this->wings->delete(dirname($file), [basename($file)]);
                    } catch (\Throwable) {
                    }
                }
                continue;
            }

            // Normal mode: restore surfaces.ini if disabled
            if ($this->wings->read($file) === null && $this->wings->read($disabledFile) !== null) {
                $restored = $this->wings->read($disabledFile);
                if ($restored !== null) {
                    $this->wings->write($file, $restored);
                }
            }

            // Check if .bak exists and restore if original was uncorrupted
            $bak = $this->wings->read($file . '.bak');
            if ($bak !== null && preg_match('/^\[SURFACE_0\]/m', $bak)) {
                $this->wings->write($file, $bak);
                continue;
            }

            $raw = $this->wings->read($file);
            if ($raw === null) {
                continue;
            }

            // Revert [CSPFACE_0] back to [SURFACE_0]
            if (preg_match('/^\[CSPFACE_0\]/m', $raw)) {
                $reverted = preg_replace('/^\[CSPFACE_0\]/m', '[SURFACE_0]', $raw, 1);
                if ($reverted !== $raw) {
                    $this->backupAndWrite($file, $reverted);
                }
            }
        }
    }

    /**
     * Compatibility alias - surfaces are always restored to stock [SURFACE_0] to preserve client checksum match.
     */
    public function patchTrackSurfaces(string $track, bool $enableCspface = true, string $layout = ''): void
    {
        $this->revertTrackSurfaces($track, $layout, false);
    }

    /**
     * Manages car checksum bypass by optionally shelving data.acd into data.acd.disabled.
     * When data.acd is not present on the server and MissingCarChecksums: true is set,
     * AssettoServer initializes 0 car checksums for that car, allowing any car mod version to connect.
     */
    public function manageCarChecksums(array $cars, bool $bypassCarChecksum = false): void
    {
        foreach ($cars as $carId) {
            $carId = trim((string) $carId);
            if ($carId === '') {
                continue;
            }
            $acdPath = "content/cars/$carId/data.acd";
            $disabledAcd = "content/cars/$carId/data.acd.disabled";

            if ($bypassCarChecksum) {
                $raw = $this->wings->read($acdPath, 50_000_000);
                if ($raw !== null) {
                    $this->wings->write($disabledAcd, $raw);
                    try {
                        $this->wings->delete("content/cars/$carId", ["data.acd"]);
                    } catch (\Throwable) {
                    }
                }
            } else {
                if ($this->wings->read($acdPath, 100) === null) {
                    $stashed = $this->wings->read($disabledAcd, 50_000_000);
                    if ($stashed !== null) {
                        $this->wings->write($acdPath, $stashed);
                    }
                }
            }
        }
    }

    private function ensureTrackParams(string $track): void
    {
        $track = self::cleanTrackName($track);
        if ($track === '') {
            return;
        }

        $raw = $this->wings->read(self::TRACK_PARAMS) ?? '';

        // Check if section [$track] already exists
        if (preg_match('/^\[\s*' . preg_quote($track, '/') . '\s*\]/m', $raw)) {
            return;
        }

        $coords = match (strtolower($track)) {
            'fn_losail' => ['name' => 'Losail International Circuit', 'lat' => '25.4886', 'lon' => '51.4542', 'tz' => 'Asia/Qatar'],
            'shuto_revival_project_beta', 'shuto_revival' => ['name' => 'Shutoko Revival Project', 'lat' => '35.6586', 'lon' => '139.7454', 'tz' => 'Asia/Tokyo'],
            default => ['name' => ucwords(str_replace(['_', '-'], ' ', $track)), 'lat' => '0.0000', 'lon' => '0.0000', 'tz' => 'UTC'],
        };

        $entry = "\n[" . $track . "]\nNAME=" . $coords['name'] . "\nLATITUDE=" . $coords['lat'] . "\nLONGITUDE=" . $coords['lon'] . "\nTIMEZONE=" . $coords['tz'] . "\n";
        $this->wings->write(self::TRACK_PARAMS, rtrim($raw) . "\n" . $entry);
    }

    private function backupAndWrite(string $path, string $content, ?string $old = null): void
    {
        $old ??= $this->wings->read($path);
        if ($old !== null && $old !== '' && $old !== $content) {
            $this->wings->write($path . '.bak', $old);
        }
        $this->wings->write($path, $content);
    }

    private function cleanServer(mixed $input): array
    {
        $out = [];
        foreach ((array) $input as $section => $pairs) {
            if (! preg_match('/^[A-Za-z0-9_]+$/', (string) $section) || ! is_array($pairs)) {
                continue;
            }
            foreach ($pairs as $key => $value) {
                if (preg_match('/^[A-Za-z0-9_.\-]+$/', (string) $key)) {
                    if ($key === 'CARS' && is_scalar($value)) {
                        $cars = self::normalizeCarList($value);
                        $out[$section][$key] = implode(';', $cars);
                    } elseif (in_array($key, ['HTTP_PORT', 'UDP_PORT', 'TCP_PORT'], true)) {
                        $port = (int) $value;
                        if ($port > 0 && $port <= 65535) {
                            $out[$section][$key] = (string) $port;
                        }
                    } else {
                        $out[$section][$key] = is_scalar($value) ? Ini::clean($value) : '';
                    }
                }
            }
        }

        return $out;
    }

    public function resolveHttpPort(array $server = []): int
    {
        // 1. Valid non-zero HTTP_PORT in server configuration
        $p = (int) ($server['SERVER']['HTTP_PORT'] ?? 0);
        if ($p > 0) {
            return $p;
        }

        // 2. Check egg startup variables (HTTP_PORT)
        if ($this->serverModel && method_exists($this->serverModel, 'variables')) {
            try {
                $variables = $this->serverModel->variables;
                if ($variables) {
                    foreach ($variables as $var) {
                        if (strtoupper((string) ($var->env_variable ?? '')) === 'HTTP_PORT') {
                            $val = (int) ($var->server_value ?? $var->variable_value ?? $var->default_value ?? 0);
                            if ($val > 0) {
                                return $val;
                            }
                        }
                    }
                }
            } catch (\Throwable) {}
        }

        // 3. Check secondary allocation (port != UDP_PORT)
        $udpPort = (int) ($server['SERVER']['UDP_PORT'] ?? 0);
        if ($this->serverModel && method_exists($this->serverModel, 'allocations')) {
            try {
                $primaryId = $this->serverModel->allocation_id ?? null;
                $allocations = $this->serverModel->allocations;
                if ($allocations) {
                    foreach ($allocations as $alloc) {
                        $allocPort = (int) ($alloc->port ?? 0);
                        $isPrimary = $primaryId !== null ? ($alloc->id === $primaryId) : (bool) ($alloc->is_default ?? false);
                        if ($allocPort > 0 && ! $isPrimary && $allocPort !== $udpPort) {
                            return $allocPort;
                        }
                    }
                }
            } catch (\Throwable) {}
        }

        // 4. Default AssettoServer HTTP port
        return 8081;
    }

    public function resolveGamePorts(array &$server): void
    {
        $server['SERVER'] = $server['SERVER'] ?? [];
        $udp = (int) ($server['SERVER']['UDP_PORT'] ?? 0);
        if ($udp <= 0) {
            if ($this->serverModel) {
                try {
                    $allocPort = (int) ($this->serverModel->allocation->port ?? 0);
                    if ($allocPort > 0) {
                        $udp = $allocPort;
                    }
                } catch (\Throwable) {}
            }
            if ($udp <= 0) {
                $udp = 9600;
            }
            $server['SERVER']['UDP_PORT'] = (string) $udp;
        }

        $tcp = (int) ($server['SERVER']['TCP_PORT'] ?? 0);
        if ($tcp <= 0) {
            $server['SERVER']['TCP_PORT'] = (string) $udp;
        }
    }

    public function resolveServerIp(): string
    {
        if ($this->serverModel) {
            try {
                if ($this->serverModel->allocation && ! empty($this->serverModel->allocation->ip)) {
                    $ip = (string) $this->serverModel->allocation->ip;
                    if ($ip !== '0.0.0.0' && $ip !== '127.0.0.1') {
                        return $ip;
                    }
                    if (! empty($this->serverModel->allocation->ip_alias)) {
                        return (string) $this->serverModel->allocation->ip_alias;
                    }
                }
            } catch (\Throwable) {}
        }

        return '';
    }

    public function getAllocations(): array
    {
        if (! $this->serverModel) {
            return [];
        }
        try {
            $out = [];
            $primaryId = $this->serverModel->allocation_id ?? null;
            if (method_exists($this->serverModel, 'allocations') && $this->serverModel->allocations) {
                foreach ($this->serverModel->allocations as $alloc) {
                    $out[] = [
                        'id' => $alloc->id ?? 0,
                        'ip' => (string) ($alloc->ip_alias ?: ($alloc->ip ?? '')),
                        'port' => (int) ($alloc->port ?? 0),
                        'isDefault' => $primaryId !== null ? ($alloc->id === $primaryId) : (bool) ($alloc->is_default ?? false),
                    ];
                }
            }

            return $out;
        } catch (\Throwable) {
            return [];
        }
    }

    public function syncDatabaseServerVariables(array $server): void
    {
        if (! $this->serverModel) {
            return;
        }
        try {
            if (! method_exists($this->serverModel, 'variables')) {
                return;
            }
            $variables = $this->serverModel->variables()->get();
            if ($variables->isEmpty()) {
                return;
            }

            $track = $server['SERVER']['TRACK'] ?? null;
            $configTrack = $server['SERVER']['CONFIG_TRACK'] ?? null;
            $cars = $server['SERVER']['CARS'] ?? null;
            $serverName = $server['SERVER']['NAME'] ?? null;
            $maxClients = $server['SERVER']['MAX_CLIENTS'] ?? null;
            $httpPort = (int) ($server['SERVER']['HTTP_PORT'] ?? 0);
            $udpPort = (int) ($server['SERVER']['UDP_PORT'] ?? 0);
            $tcpPort = (int) ($server['SERVER']['TCP_PORT'] ?? 0);

            foreach ($variables as $var) {
                $env = strtoupper((string) ($var->env_variable ?? ''));
                $val = null;

                if ($env === 'HTTP_PORT' && $httpPort > 0) {
                    $val = (string) $httpPort;
                } elseif (($env === 'UDP_PORT' || $env === 'SERVER_PORT') && $udpPort > 0) {
                    $val = (string) $udpPort;
                } elseif ($env === 'TCP_PORT' && $tcpPort > 0) {
                    $val = (string) $tcpPort;
                } elseif ($env === 'TRACK' && $track !== null && $track !== '') {
                    $val = (string) $track;
                } elseif (($env === 'CONFIG_TRACK' || $env === 'TRACK_CONFIG') && $configTrack !== null) {
                    $val = (string) $configTrack;
                } elseif ($env === 'CARS' && $cars !== null && $cars !== '') {
                    $val = (string) $cars;
                } elseif (($env === 'SERVER_NAME' || $env === 'NAME') && $serverName !== null && $serverName !== '') {
                    $val = (string) $serverName;
                } elseif (($env === 'MAX_CLIENTS' || $env === 'MAX_PLAYERS') && $maxClients !== null && $maxClients !== '') {
                    $val = (string) $maxClients;
                }

                if ($val !== null) {
                    \Illuminate\Support\Facades\DB::table('server_variables')->updateOrInsert(
                        [
                            'server_id' => $this->serverModel->id,
                            'variable_id' => $var->id,
                        ],
                        [
                            'variable_value' => $val,
                            'updated_at' => now(),
                        ]
                    );
                }
            }
        } catch (\Throwable) {
            // Database variable sync is best-effort
        }
    }

    private function cleanSlots(mixed $input): array
    {
        $slots = [];
        foreach ((array) $input as $slot) {
            if (! is_array($slot)) {
                continue;
            }
            $clean = [];
            foreach ($slot as $key => $value) {
                if (preg_match('/^[A-Z][A-Z0-9_]*$/', (string) $key) && is_scalar($value)) {
                    $clean[$key] = Ini::clean($value);
                }
            }
            foreach (['MODEL', 'SKIN'] as $key) {
                if (! preg_match('/^[A-Za-z0-9 _.\-]*$/', $clean[$key] ?? '')) {
                    throw new \InvalidArgumentException("Invalid $key value: " . ($clean[$key] ?? ''));
                }
            }
            if (($clean['MODEL'] ?? '') !== '') {
                $slots[] = $clean;
            }
        }

        return $slots;
    }
}
