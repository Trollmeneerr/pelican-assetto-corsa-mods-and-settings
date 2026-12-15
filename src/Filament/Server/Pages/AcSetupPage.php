<?php

namespace AcManager\Filament\Server\Pages;

use AcManager\Filament\Server\Pages\Concerns\InteractsWithAcServer;
use AcManager\Services\Catalog;
use AcManager\Services\CmLinks;
use AcManager\Services\PanelCache;
use AcManager\Services\S3Content;
use AcManager\Services\ServerConfig;
use AcManager\Services\WingsClient;
use AcManager\Support\EntryList;
use AcManager\Support\LabeledActions;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\CodeEditor;
use Filament\Forms\Components\CodeEditor\Enums\Language;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Image;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;

/**
 * AC Server Setup: one form over cfg/server_cfg.ini, cfg/entry_list.ini, cfg/extra_cfg.yml, cfg/csp_extra_options.ini
 * and the welcome message. Reading and writing (backups, sanitising, CSP payloads, checksum handling) stays in ServerConfig.
 *
 * @property Schema $form
 */
class AcSetupPage extends Page implements HasForms
{
    use InteractsWithAcServer;
    use InteractsWithForms;

    protected string $view = 'assetto-corsa-manager::setup';

    protected static ?string $slug = 'ac-setup';

    protected static ?int $navigationSort = 41;

    protected static string|\BackedEnum|null $navigationIcon = 'tabler-adjustments-horizontal';

    public ?array $data = [];

    /** server_cfg.ini as read, so keys the form does not show survive a save. */
    public array $ini = [];

    /** csp_extra_options.ini as read. */
    public array $csp = [];

    /** extra_cfg.yml: raw text, and the parsed tree as JSON (objects must not turn into arrays). */
    public string $extraRaw = '';

    public ?string $extraTreeJson = null;

    public array $installedPlugins = [];

    public array $allocations = [];

    public ?string $loadError = null;

    private const BOOL_KEYS = [
        'REGISTER_TO_LOBBY', 'PICKUP_MODE_ENABLED', 'LOCKED_ENTRY_LIST', 'STABILITY_ALLOWED', 'AUTOCLUTCH_ALLOWED',
        'TYRE_BLANKETS_ALLOWED', 'FORCE_VIRTUAL_MIRROR', 'DISABLE_CHECKSUMS', 'BYPASS_TRACK_CHECKSUMS', 'BYPASS_CAR_CHECKSUMS',
    ];

    private const STOCK_WEATHER = [
        '1_heavy_fog' => 'Heavy fog', '2_light_fog' => 'Light fog', '3_clear' => 'Clear', '4_mid_clear' => 'Mostly clear',
        '5_light_clouds' => 'Light clouds', '6_mid_clouds' => 'Cloudy', '7_heavy_clouds' => 'Overcast',
    ];

    private const DEFAULT_LAYOUT = '__default';

    public const AI_DEFAULTS = [
        'MaxAiTargetCount' => 150, 'AiPerPlayerTargetCount' => 10, 'PlayerRadiusMeters' => 1200, 'PlayerPositionOffsetMeters' => 100,
        'PlayerAfkTimeoutSeconds' => 120, 'MinAiSafetyDistanceMeters' => 12, 'MaxAiSafetyDistanceMeters' => 18,
        'MinSpawnDistancePoints' => 20, 'MaxSpawnDistancePoints' => 400, 'TwoWayTraffic' => false,
        'MaxPlayerDistanceToAiSplineMeters' => 200, 'SplineHeightOffsetMeters' => 0.05, 'MaxSpeedKph' => 350,
        'RightLaneOffsetKph' => 0, 'MaxSpeedVariationPercent' => 0.05,
    ];

    private const AI_PRESETS = [
        'highway' => ['Dense highway', 'Shutoko / SRP style: lots of traffic at highway speed.', ['MaxAiTargetCount' => 150, 'AiPerPlayerTargetCount' => 12, 'PlayerRadiusMeters' => 800, 'PlayerPositionOffsetMeters' => 120, 'PlayerAfkTimeoutSeconds' => 120, 'MinAiSafetyDistanceMeters' => 12, 'MaxAiSafetyDistanceMeters' => 18, 'MinSpawnDistancePoints' => 25, 'MaxSpawnDistancePoints' => 500, 'TwoWayTraffic' => false, 'MaxPlayerDistanceToAiSplineMeters' => 150, 'SplineHeightOffsetMeters' => 0.05, 'MaxSpeedKph' => 120, 'RightLaneOffsetKph' => 20, 'MaxSpeedVariationPercent' => 0.15]],
        'trackday' => ['Track day', 'AI drives at race pace on a circuit.', ['MaxAiTargetCount' => 60, 'AiPerPlayerTargetCount' => 6, 'MaxSpeedKph' => 350, 'RightLaneOffsetKph' => 0, 'MaxSpeedVariationPercent' => 0.05, 'PlayerRadiusMeters' => 2500, 'PlayerPositionOffsetMeters' => 200, 'PlayerAfkTimeoutSeconds' => 180, 'MinAiSafetyDistanceMeters' => 12, 'MaxAiSafetyDistanceMeters' => 16, 'MinSpawnDistancePoints' => 15, 'MaxSpawnDistancePoints' => 400, 'TwoWayTraffic' => false, 'MaxPlayerDistanceToAiSplineMeters' => 200, 'SplineHeightOffsetMeters' => 0.05]],
        'twoway' => ['Two-way mountain pass', 'Touge: traffic in both directions, lower speeds.', ['MaxAiTargetCount' => 100, 'AiPerPlayerTargetCount' => 10, 'PlayerRadiusMeters' => 800, 'PlayerPositionOffsetMeters' => 100, 'PlayerAfkTimeoutSeconds' => 120, 'MinAiSafetyDistanceMeters' => 12, 'MaxAiSafetyDistanceMeters' => 18, 'MinSpawnDistancePoints' => 25, 'MaxSpawnDistancePoints' => 500, 'TwoWayTraffic' => true, 'MaxPlayerDistanceToAiSplineMeters' => 150, 'SplineHeightOffsetMeters' => 0.05, 'MaxSpeedKph' => 100, 'RightLaneOffsetKph' => 0, 'MaxSpeedVariationPercent' => 0.12]],
        'relaxed' => ['Casual cruising', 'Light, slow traffic for relaxed driving.', ['MaxAiTargetCount' => 60, 'AiPerPlayerTargetCount' => 8, 'PlayerRadiusMeters' => 1000, 'PlayerPositionOffsetMeters' => 100, 'PlayerAfkTimeoutSeconds' => 120, 'MinAiSafetyDistanceMeters' => 14, 'MaxAiSafetyDistanceMeters' => 22, 'MinSpawnDistancePoints' => 30, 'MaxSpawnDistancePoints' => 600, 'TwoWayTraffic' => false, 'MaxPlayerDistanceToAiSplineMeters' => 150, 'SplineHeightOffsetMeters' => 0.05, 'MaxSpeedKph' => 90, 'RightLaneOffsetKph' => 10, 'MaxSpeedVariationPercent' => 0.10]],
    ];

    /** id => [name, group, description] */
    private const PLUGINS = [
        'RandomWeatherPlugin' => ['Random weather', 'Weather', 'Random CSP WeatherFX weather changes.'],
        'LiveWeatherPlugin' => ['Live weather', 'Weather', 'Real-world weather from OpenWeatherMap.'],
        'VotingWeatherPlugin' => ['Weather voting', 'Weather', 'Players vote for the weather (/vote weather).'],
        'TimeDilationPlugin' => ['Time dilation', 'Weather', 'Speed up or slow down the in-game clock.'],
        'FastTravelPlugin' => ['Fast travel', 'Gameplay', 'Teleport commands (/goto, /tp) on open maps.'],
        'CustomCommandPlugin' => ['Custom commands', 'Gameplay', 'Your own chat commands and timed announcements.'],
        'RaceChallengePlugin' => ['Race challenges', 'Gameplay', 'Flash headlights to start a 1v1 race.'],
        'TagModePlugin' => ['Tag mode', 'Gameplay', 'Tag / infection minigame.'],
        'VotingPresetPlugin' => ['Preset voting', 'Gameplay', 'Players vote to switch track or preset.'],
        'AutoModerationPlugin' => ['Auto moderation', 'Moderation', 'Kicks for crashing, wrong-way driving and similar.'],
        'WordFilterPlugin' => ['Word filter', 'Moderation', 'Filters chat.'],
        'ReportPlugin' => ['Player reports', 'Moderation', 'Players can /report others to admins.'],
        'DiscordAuditPlugin' => ['Discord audit', 'Moderation', 'Joins, chat, kicks and bans to a Discord webhook.'],
        'GeoIPPlugin' => ['GeoIP', 'Moderation', 'Logs which country players connect from.'],
        'PatreonOvertakePlugin' => ['Overtake scoring', 'Patreon', 'Scores and combos for overtaking traffic.'],
        'PatreonSpeedTrapPlugin' => ['Speed traps', 'Patreon', 'Speed cameras with leaderboards.'],
        'PatreonSafetyRatingPlugin' => ['Safety rating', 'Patreon', 'Driver safety rating from clean driving.'],
        'PatreonRaceChallengePlugin' => ['TXR battles', 'Patreon', 'Tokyo Xtreme Racer style rival battles.'],
        'ClientSecurityPlugin' => ['Client security', 'Patreon', 'Anti-cheat client checks.'],
        'PatreonTimingPlugin' => ['Sector timing', 'Patreon', 'Checkpoint timing and leaderboards.'],
        'PatreonReservedSlotsPlugin' => ['Reserved slots', 'Patreon', 'Keep slots free for VIPs and staff.'],
        'PatreonChatRolesPlugin' => ['Chat roles', 'Patreon', 'Name colours and chat badges.'],
    ];

    public static function getNavigationLabel(): string
    {
        return 'AC Server Setup';
    }

    public function getTitle(): string
    {
        return 'Server Setup';
    }

    public function getSubheading(): ?string
    {
        return 'Changes are written to the server config files when you save. Restart the server to apply them.';
    }

    public function mount(): void
    {
        $this->loadConfig();
    }

    protected function loadConfig(): void
    {
        $server = $this->acServer();
        try {
            $conf = (new ServerConfig(WingsClient::forServer($server), $server))->read();
        } catch (\Throwable $e) {
            report($e);
            $this->loadError = 'The game server node did not answer (' . class_basename($e) . '). The config files cannot be read until it is reachable again.';
            $this->form->fill([]);

            return;
        }
        $this->loadError = null;

        $ini = is_array($conf['server']) ? $conf['server'] : [];
        $ini['SERVER'] ??= [];
        $S = &$ini['SERVER'];
        foreach (['UDP_PORT' => $conf['defaultUdpPort'] ?? 9600, 'HTTP_PORT' => $conf['defaultHttpPort'] ?? 8081] as $k => $def) {
            if (empty($S[$k]) || $S[$k] === '0') {
                $S[$k] = (string) $def;
            }
        }
        if (empty($S['TCP_PORT']) || $S['TCP_PORT'] === '0') {
            $S['TCP_PORT'] = $S['UDP_PORT'];
        }
        $S['BYPASS_TRACK_CHECKSUMS'] ??= '0';
        $S['BYPASS_CAR_CHECKSUMS'] ??= '0';
        $ini['WEATHER_0'] ??= ['GRAPHICS' => '3_clear', 'BASE_TEMPERATURE_AMBIENT' => '20', 'BASE_TEMPERATURE_ROAD' => '10', 'VARIATION_AMBIENT' => '1', 'VARIATION_ROAD' => '1'];
        if (trim((string) ($ini['WEATHER_0']['GRAPHICS'] ?? '')) === '') {
            $ini['WEATHER_0']['GRAPHICS'] = '3_clear';
        }
        $ini['PRACTICE'] ??= ['NAME' => 'Freeroam', 'TIME' => '9999', 'IS_OPEN' => '1'];
        unset($S);
        $this->ini = $ini;

        $this->csp = is_array($conf['csp']) ? $conf['csp'] : (array) $conf['csp'];
        $extra = $conf['extra'] ?? [];
        $this->extraRaw = (string) ($extra['raw'] ?? '');
        $this->extraTreeJson = ! empty($extra['treeOk']) ? json_encode($extra['tree']) : null;
        $this->installedPlugins = $conf['installedPlugins'] ?? [];
        $this->allocations = $conf['allocations'] ?? [];

        $graphics = (string) $ini['WEATHER_0']['GRAPHICS'];
        $rp = $this->csp['RAIN_PREVIEW'] ?? null;
        $tree = $this->extraTreeJson ? json_decode($this->extraTreeJson, false) : null;

        $aiParams = self::AI_DEFAULTS;
        foreach (array_keys(self::AI_DEFAULTS) as $k) {
            if (is_object($tree) && isset($tree->AiParams) && is_object($tree->AiParams) && isset($tree->AiParams->{$k})) {
                $aiParams[$k] = $tree->AiParams->{$k};
            } elseif (preg_match('/^[ \t]*' . $k . ':\s*([0-9.a-zA-Z-]+)/mi', $this->extraRaw, $m)) {
                $aiParams[$k] = in_array(strtolower($m[1]), ['true', 'false'], true) ? strtolower($m[1]) === 'true' : (float) $m[1];
            }
        }

        $active = $extra['enablePlugins'] ?? [];

        $this->form->fill([
            'server' => $ini,
            'trackId' => ServerConfig::cleanTrackName((string) ($ini['SERVER']['TRACK'] ?? '')) ?: null,
            'layout' => ($ini['SERVER']['CONFIG_TRACK'] ?? '') === '' ? self::DEFAULT_LAYOUT : $ini['SERVER']['CONFIG_TRACK'],
            'entries' => collect($conf['entries'] ?? [])->mapWithKeys(fn ($e) => [(string) Str::uuid() => self::entryToRow($e)])->all(),
            'welcomeText' => (string) ($conf['welcomeText'] ?? 'Welcome to the server!'),
            'freeroam' => (string) ($ini['PRACTICE']['TIME'] ?? '') === '9999' || strtolower((string) ($ini['PRACTICE']['NAME'] ?? '')) === 'freeroam',
            'useSteamAuth' => (bool) ($extra['useSteamAuth'] ?? false),
            'maxPlayerCount' => (int) ($extra['maxPlayerCount'] ?? 0),
            'weatherId' => preg_replace('/(_type=\d+|_time=[^_\s]+|_mult=[^_\s]+).*$/i', '', $graphics) ?: '3_clear',
            'rain' => [
                'enabled' => (bool) preg_match('/_type=\d+/i', $graphics) || (bool) $rp,
                'intensity' => (float) ($rp['INTENSITY'] ?? 1.0),
                'physics' => ($rp['WITH_PHYSICS'] ?? '1') !== '0',
                'required' => ($rp['REQUIRED'] ?? '1') !== '0',
            ],
            'clock' => AcOverviewPage::clock($graphics, $ini['SERVER']['SUN_ANGLE'] ?? null) ?? '13:00',
            'timeMult' => preg_match('/_mult=([0-9.]+)/i', $graphics, $m) ? $m[1] : ($ini['SERVER']['TIME_OF_DAY_MULT'] ?? '1'),
            'ai' => [
                'enabled' => is_object($tree) ? ! empty($tree->EnableAi) : (bool) preg_match('/^[ \t]*EnableAi:\s*true/mi', $this->extraRaw),
                'params' => $aiParams,
            ],
            'plugins' => array_values($active),
            'newPlugins' => [],
            'extraRawEdit' => $this->extraRaw,
        ]);
    }

    private static function entryToRow(array $e): array
    {
        $role = ($e['SPECTATOR_MODE'] ?? '0') === '1' ? 'spectator' : (in_array($e['AI'] ?? '', ['auto', 'fixed'], true) ? $e['AI'] : 'player');
        $extra = array_diff_key($e, array_flip(['MODEL', 'SKIN', 'SPECTATOR_MODE', 'AI', 'DRIVERNAME', 'GUID']));

        return [
            '_selected' => false,   // tickbox for "With selected"; never written to the entry list
            '_extra' => json_encode($extra),
            'MODEL' => (string) ($e['MODEL'] ?? ''),
            'SKIN' => (string) ($e['SKIN'] ?? ''),
            'ROLE' => $role,
            'DRIVERNAME' => (string) ($e['DRIVERNAME'] ?? ''),
            'GUID' => (string) ($e['GUID'] ?? ''),
        ];
    }

    private static function rowToEntry(array $r): array
    {
        $extra = json_decode((string) ($r['_extra'] ?? '{}'), true) ?: [];
        $role = $r['ROLE'] ?? 'player';

        return array_merge(['TEAM' => '', 'BALLAST' => '0', 'RESTRICTOR' => '0'], $extra, [
            'MODEL' => (string) ($r['MODEL'] ?? ''),
            'SKIN' => (string) ($r['SKIN'] ?? ''),
            'SPECTATOR_MODE' => $role === 'spectator' ? '1' : '0',
            'DRIVERNAME' => (string) ($r['DRIVERNAME'] ?? ''),
            'GUID' => (string) ($r['GUID'] ?? ''),
            'AI' => in_array($role, ['auto', 'fixed'], true) ? $role : '',
        ]);
    }

    /* ================================================================== form */

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->disabled(fn () => ! $this->canWrite() || $this->loadError !== null)
            ->components([
                Callout::make("Can't reach the game server")
                    ->description(fn () => $this->loadError)
                    ->danger()
                    ->visible(fn () => $this->loadError !== null),
                Callout::make('Check before restarting')
                    ->description(fn (Get $get) => implode(' ', $this->problems($get)))
                    ->warning()
                    ->visible(fn (Get $get) => $this->loadError === null && $this->problems($get) !== []),
                Tabs::make('Setup')
                    ->persistTabInQueryString('tab')
                    ->visible(fn () => $this->loadError === null)
                    ->tabs([
                        $this->serverTab(),
                        $this->trackTab(),
                        $this->carsTab(),
                        $this->weatherTab(),
                        $this->aiTab(),
                        $this->pluginsTab(),
                        $this->advancedTab(),
                    ]),
            ]);
    }

    /** Things that will stop the server starting or behaving as expected. */
    protected function problems(Get $get): array
    {
        $c = $this->catalog();
        $out = [];
        $trackId = $get('trackId');
        $track = $trackId ? collect($c['tracks'])->firstWhere('id', $trackId) : null;
        if (! $trackId) {
            $out[] = 'No track is chosen.';
        } elseif (! $track) {
            $out[] = "Track \"$trackId\" is not installed.";
        }
        $entries = (array) $get('entries');
        if (! $entries) {
            $out[] = 'The grid is empty, so nobody can join.';
        }
        $installed = collect($c['cars'])->pluck('id')->all();
        $missing = collect($entries)->pluck('MODEL')->filter()->unique()->reject(fn ($m) => in_array($m, $installed, true))->values()->all();
        if ($missing) {
            $out[] = 'Cars not installed: ' . implode(', ', array_slice($missing, 0, 5)) . (count($missing) > 5 ? ' and ' . (count($missing) - 5) . ' more' : '') . '.';
        }
        if ($get('ai.enabled')) {
            if ($track && ! $this->layoutHasAi($track, (string) $get('layout'))) {
                $out[] = 'AI traffic is on, but this track layout has no AI spline (fast_lane.ai); AI will be switched off when you save.';
            }
            if ($entries && ! collect($entries)->whereIn('ROLE', ['auto', 'fixed'])->count()) {
                $out[] = 'AI traffic is on, but no grid slots are set to AI.';
            }
        }
        $max = (int) $get('server.SERVER.MAX_CLIENTS');
        if ($max && $entries && $max > count($entries)) {
            $out[] = "Max players ($max) is more than the number of grid slots (" . count($entries) . ').';
        }

        return $out;
    }

    private function layoutHasAi(array $track, string $layout): bool
    {
        $layout = $layout === self::DEFAULT_LAYOUT ? '' : $layout;
        $l = collect($track['layouts'])->firstWhere('id', $layout);

        return $l ? ! empty($l['hasAi']) : ! empty($track['hasAi']);
    }

    private static function iniBool(string $key, string $label): Toggle
    {
        return Toggle::make("server.SERVER.$key")
            ->label($label)
            ->formatStateUsing(fn ($state) => in_array($state, ['1', 1, true, 'true'], true))
            ->dehydrateStateUsing(fn ($state) => $state ? '1' : '0');
    }

    private static function iniNumber(string $path, string $label): TextInput
    {
        return TextInput::make("server.$path")->label($label)->numeric();
    }

    protected function serverTab(): Tab
    {
        $assists = ['0' => 'Not allowed', '1' => 'Car default', '2' => 'Forced on'];

        return Tab::make('Server')->key('server')->icon('tabler-server')->schema([
            Section::make('Name and access')->columns(2)->schema([
                TextInput::make('server.SERVER.NAME')->label('Server name')->required()->maxLength(120)->columnSpanFull(),
                TextInput::make('server.SERVER.PASSWORD')->label('Join password')->password()->revealable()->helperText('Leave empty for a public server.'),
                TextInput::make('server.SERVER.ADMIN_PASSWORD')->label('Admin password')->password()->revealable()->helperText('Type /admin <password> in chat to become admin.'),
                TextInput::make('server.SERVER.MAX_CLIENTS')->label('Max players')->numeric()->minValue(1)->maxValue(500),
                self::iniBool('REGISTER_TO_LOBBY', 'Show in the public server list'),
                Textarea::make('welcomeText')->label('Welcome message')->rows(3)->columnSpanFull()
                    ->helperText('Shown to players when they join. The rain line is added automatically when rain is on.'),
            ]),
            Section::make('Session')->columns(2)->schema([
                Toggle::make('freeroam')->label('Freeroam (endless practice session, join any time)')->live()->columnSpanFull(),
                TextInput::make('server.PRACTICE.TIME')->label('Practice length (minutes)')->numeric()->hidden(fn (Get $get) => (bool) $get('freeroam')),
                self::iniBool('PICKUP_MODE_ENABLED', 'Players can join during a session')->hidden(fn (Get $get) => (bool) $get('freeroam')),
                self::iniBool('LOCKED_ENTRY_LIST', 'Only drivers listed on the grid (by Steam GUID) can join'),
            ]),
            Section::make('Rules and assists')->columns(3)->collapsible()->schema([
                Select::make('server.SERVER.ABS_ALLOWED')->label('ABS')->options($assists)->native(false),
                Select::make('server.SERVER.TC_ALLOWED')->label('Traction control')->options($assists)->native(false),
                self::iniBool('STABILITY_ALLOWED', 'Stability control allowed'),
                self::iniNumber('SERVER.DAMAGE_MULTIPLIER', 'Damage (%)'),
                self::iniNumber('SERVER.FUEL_RATE', 'Fuel use (%)'),
                self::iniNumber('SERVER.TYRE_WEAR_RATE', 'Tyre wear (%)'),
                self::iniNumber('SERVER.ALLOWED_TYRES_OUT', 'Tyres allowed off track'),
                self::iniNumber('SERVER.MAX_BALLAST_KG', 'Max ballast (kg)'),
                self::iniBool('AUTOCLUTCH_ALLOWED', 'Auto clutch allowed'),
                self::iniBool('TYRE_BLANKETS_ALLOWED', 'Tyre blankets'),
                self::iniBool('FORCE_VIRTUAL_MIRROR', 'Force virtual mirror'),
            ]),
            Section::make('Voting and kicks')->columns(4)->collapsible()->collapsed()->schema([
                Select::make('server.SERVER.BLACKLIST_MODE')->label('Kicked players')->native(false)
                    ->options(['0' => 'Can rejoin after restart', '1' => 'Banned permanently', '2' => 'Can rejoin straight away']),
                self::iniNumber('SERVER.KICK_QUORUM', 'Kick vote needed (%)'),
                self::iniNumber('SERVER.VOTING_QUORUM', 'Other votes needed (%)'),
                self::iniNumber('SERVER.VOTE_DURATION', 'Vote duration (s)'),
            ]),
            Section::make('Network')->columns(3)->collapsible()->collapsed()
                ->description(fn () => $this->allocations ? 'Ports assigned to this server: ' . collect($this->allocations)->map(fn ($a) => is_array($a) ? ($a['port'] ?? '') : $a)->filter()->implode(', ') : null)
                ->schema([
                    TextInput::make('server.SERVER.UDP_PORT')->label('UDP port')->numeric()->minValue(1)->maxValue(65535),
                    TextInput::make('server.SERVER.TCP_PORT')->label('TCP port')->numeric()->minValue(1)->maxValue(65535),
                    TextInput::make('server.SERVER.HTTP_PORT')->label('HTTP port')->numeric()->minValue(1)->maxValue(65535),
                    self::iniNumber('SERVER.CLIENT_SEND_INTERVAL_HZ', 'Client update rate (Hz)'),
                    self::iniNumber('SERVER.NUM_THREADS', 'Threads'),
                ]),
            Section::make('Connection checks')->columns(2)->collapsible()->collapsed()
                ->description('Modded cars often have no encrypted data, so checks are relaxed by default.')
                ->schema([
                    Toggle::make('useSteamAuth')->label('Verify Steam tickets')->helperText('Off lets players join without Steam verification.'),
                    self::iniBool('DISABLE_CHECKSUMS', 'Skip car checksum checks'),
                    self::iniBool('BYPASS_TRACK_CHECKSUMS', 'Skip track checksum checks'),
                    self::iniBool('BYPASS_CAR_CHECKSUMS', 'Hide data.acd so car data is not compared'),
                ]),
        ]);
    }

    protected function trackTab(): Tab
    {
        return Tab::make('Track')->key('track')->icon('tabler-road')->schema([
            Section::make('Track')->columns(2)->schema([
                Select::make('trackId')
                    ->label('Track')
                    ->searchable()
                    ->native(false)
                    ->live()
                    ->options(fn (Get $get) => $this->trackOptions($get('trackId')))
                    ->afterStateUpdated(function (?string $state, Set $set) {
                        $track = collect($this->catalog()['tracks'])->firstWhere('id', $state);
                        $layouts = $track['layouts'] ?? [];
                        $withAi = collect($layouts)->first(fn ($l) => ! empty($l['hasAi']) && $l['id'] !== '');
                        $defaultHasAi = collect($layouts)->first(fn ($l) => $l['id'] === '' && ! empty($l['hasAi']));
                        $pick = ($withAi && ! $defaultHasAi) ? $withAi : (collect($layouts)->firstWhere('id', '') ?? $layouts[0] ?? null);
                        $set('layout', ($pick['id'] ?? '') === '' ? self::DEFAULT_LAYOUT : $pick['id']);
                    })
                    ->helperText(fn () => $this->catalog()['tracks'] ? null : 'No tracks installed yet. Upload one on the AC Content page.'),
                Select::make('layout')
                    ->label('Layout')
                    ->native(false)
                    ->live()
                    ->selectablePlaceholder(false)
                    ->options(fn (Get $get) => $this->layoutOptions($get('trackId')))
                    ->visible(fn (Get $get) => count($this->layoutOptions($get('trackId'))) > 1),
                Image::make(fn (Get $get) => $this->selectedTrackThumb($get) ?? '', 'Track preview')
                    ->imageHeight('9rem')
                    ->visible(fn (Get $get) => $this->selectedTrackThumb($get) !== null),
                Text::make(fn (Get $get) => $this->selectedTrackMeta($get))->color('gray'),
            ]),
            Section::make('Track grip')->columns(4)->collapsible()
                ->description('How much rubber is on the road at the start, and how fast it builds up.')
                ->headerActions([
                    Action::make('gripDry')->label('Dry preset')->color('gray')->size('sm')->action(fn (Set $set) => $this->setMany($set, 'server.DYNAMIC_TRACK.', ['SESSION_START' => '98', 'RANDOMNESS' => '1', 'SESSION_TRANSFER' => '90', 'LAP_GAIN' => '50'])),
                    Action::make('gripWet')->label('Slippery preset')->color('gray')->size('sm')->action(fn (Set $set) => $this->setMany($set, 'server.DYNAMIC_TRACK.', ['SESSION_START' => '85', 'RANDOMNESS' => '1', 'SESSION_TRANSFER' => '100', 'LAP_GAIN' => '700'])),
                ])
                ->schema([
                    self::iniNumber('DYNAMIC_TRACK.SESSION_START', 'Start grip (%)'),
                    self::iniNumber('DYNAMIC_TRACK.RANDOMNESS', 'Randomness'),
                    self::iniNumber('DYNAMIC_TRACK.SESSION_TRANSFER', 'Grip kept between sessions (%)'),
                    self::iniNumber('DYNAMIC_TRACK.LAP_GAIN', 'Laps per 1% grip'),
                ]),
        ]);
    }

    private function trackOptions(?string $current): array
    {
        $out = [];
        foreach ($this->catalog()['tracks'] as $t) {
            $out[$t['id']] = $t['name'] . ($t['name'] !== $t['id'] ? ' (' . $t['id'] . ')' : '') . (! empty($t['hasAi']) || collect($t['layouts'])->contains('hasAi', true) ? ' · AI' : '');
        }
        if ($current && ! isset($out[$current])) {
            $out[$current] = $current . ' (not installed)';
        }
        asort($out, SORT_NATURAL | SORT_FLAG_CASE);

        return $out;
    }

    private function layoutOptions(?string $trackId): array
    {
        $track = $trackId ? collect($this->catalog()['tracks'])->firstWhere('id', $trackId) : null;
        $out = [];
        foreach ($track['layouts'] ?? [] as $l) {
            $out[$l['id'] === '' ? self::DEFAULT_LAYOUT : $l['id']] = ($l['id'] === '' ? 'Default' : $l['name']) . (! empty($l['hasAi']) ? ' · AI' : '');
        }

        return $out;
    }

    private function selectedTrackThumb(Get $get): ?string
    {
        $track = collect($this->catalog()['tracks'])->firstWhere('id', $get('trackId'));
        if (! $track) {
            return null;
        }
        $layout = (string) $get('layout');

        return $this->thumb($this->trackThumbPath($track, $layout === self::DEFAULT_LAYOUT ? '' : $layout));
    }

    private function selectedTrackMeta(Get $get): string
    {
        $track = collect($this->catalog()['tracks'])->firstWhere('id', $get('trackId'));
        if (! $track) {
            return '';
        }
        $layout = (string) $get('layout');
        $l = collect($track['layouts'])->firstWhere('id', $layout === self::DEFAULT_LAYOUT ? '' : $layout) ?? $track['layouts'][0] ?? [];

        return implode(' · ', array_filter([$l['city'] ?? '', $l['country'] ?? '', $l['length'] ?? '', $this->layoutHasAi($track, $layout) ? 'AI spline found' : 'No AI spline']));
    }

    protected function carsTab(): Tab
    {
        $roles = EntryList::ROLES;
        $ticked = fn (Get $get) => array_filter((array) $get('entries'), fn ($row) => ! empty($row['_selected']));
        $nothingTicked = fn () => Notification::make()->title('No slots ticked')->body('Tick the slots in the list first.')->warning()->send();

        return Tab::make('Cars & grid')->key('cars')->icon('tabler-car')->schema([
            Section::make('Grid')
                ->description(fn (Get $get) => $this->gridSummary((array) $get('entries')))
                ->headerActions([
                    Action::make('addCars')
                        ->label('Add cars')
                        ->icon('tabler-plus')
                        ->modalHeading('Add cars to the grid')
                        ->modalSubmitActionLabel('Add')
                        ->schema([
                            CheckboxList::make('cars')->label('Cars')->searchable()->bulkToggleable()->columns(2)->required()
                                ->extraAttributes(['style' => 'max-height:22rem;overflow-y:auto'])
                                ->options(fn () => collect($this->catalog()['cars'])->mapWithKeys(fn ($c) => [$c['id'] => $c['name'] . ($c['name'] !== $c['id'] ? ' (' . $c['id'] . ')' : '')])->sort()->all()),
                            Grid::make(3)->schema([
                                TextInput::make('qty')->label('Slots per car')->numeric()->minValue(1)->maxValue(200)->default(1)->required(),
                                Select::make('role')->label('Slot type')->options($roles)->default('player')->native(false)->selectablePlaceholder(false),
                                Select::make('skins')->label('Skins')->options(['random' => 'Random', 'first' => 'First skin'])->default('random')->native(false)->selectablePlaceholder(false),
                            ]),
                        ])
                        ->action(function (array $data, Get $get, Set $set) {
                            $entries = (array) $get('entries');
                            $cars = array_values(array_filter($this->catalog()['cars'], fn ($car) => in_array($car['id'], (array) $data['cars'], true)));
                            $new = EntryList::newSlots($cars, (int) $data['qty'], (string) $data['role'], (string) $data['skins']);
                            foreach ($new as $slot) {
                                $entries[(string) Str::uuid()] = self::entryToRow($slot);
                            }
                            $set('entries', $entries);
                            Notification::make()->title('Added ' . count($new) . ' slots')->body('Save to write them to the entry list.')->success()->send();
                        }),
                    Action::make('tickAll')
                        ->label('Select all / none')
                        ->icon('tabler-checks')
                        ->color('gray')
                        ->action(function (Get $get, Set $set) use ($ticked) {
                            $entries = (array) $get('entries');
                            $on = count($ticked($get)) < count($entries);
                            $set('entries', array_map(fn ($row) => ['_selected' => $on] + $row, $entries));
                        }),
                    LabeledActions::menu(ActionGroup::make([
                        Action::make('tickedRole')
                            ->label('Set slot type')
                            ->icon('tabler-users')
                            ->schema([Select::make('to')->label('Slot type')->options($roles)->native(false)->required()])
                            ->action(function (array $data, Get $get, Set $set) use ($ticked, $nothingTicked) {
                                if (! $rows = $ticked($get)) {
                                    return $nothingTicked();
                                }
                                $set('entries', array_replace((array) $get('entries'), array_map(fn ($row) => ['ROLE' => $data['to']] + $row, $rows)));
                            }),
                        Action::make('tickedDuplicate')
                            ->label('Duplicate')
                            ->icon('tabler-copy')
                            ->schema([TextInput::make('copies')->label('Copies of each slot')->integer()->minValue(1)->maxValue(50)->default(1)->required()])
                            ->action(function (array $data, Get $get, Set $set) use ($ticked, $nothingTicked) {
                                if (! $rows = $ticked($get)) {
                                    return $nothingTicked();
                                }
                                $out = [];
                                foreach ((array) $get('entries') as $key => $row) {
                                    $out[$key] = $row;
                                    for ($i = 0; isset($rows[$key]) && $i < (int) $data['copies']; $i++) {
                                        // A Steam GUID reserves one slot for one player, so copies do not get it.
                                        $out[(string) Str::uuid()] = ['GUID' => '', '_selected' => false] + $row;
                                    }
                                }
                                $set('entries', $out);
                            }),
                        Action::make('tickedRemove')
                            ->label('Remove')
                            ->icon('tabler-trash')
                            ->color('danger')
                            ->action(function (Get $get, Set $set) use ($ticked, $nothingTicked) {
                                if (! $rows = $ticked($get)) {
                                    return $nothingTicked();
                                }
                                $set('entries', array_diff_key((array) $get('entries'), $rows));
                            }),
                    ])->label('With selected')->icon('tabler-list-check')->color('gray'))->button(),
                    Action::make('randomSkins')
                        ->label('Shuffle skins')
                        ->icon('tabler-arrows-shuffle')
                        ->color('gray')
                        ->action(function (Get $get, Set $set) {
                            $entries = (array) $get('entries');
                            foreach ($entries as $k => $row) {
                                $skins = collect($this->catalog()['cars'])->firstWhere('id', $row['MODEL'] ?? '')['skins'] ?? [];
                                if ($skins) {
                                    $entries[$k]['SKIN'] = $skins[array_rand($skins)];
                                }
                            }
                            $set('entries', $entries);
                        }),
                    Action::make('setRoles')
                        ->label('Set slot types')
                        ->icon('tabler-users')
                        ->color('gray')
                        ->schema([
                            Select::make('from')->label('Change')->native(false)->selectablePlaceholder(false)->default('all')
                                ->options(['all' => 'All slots', 'notFirst' => 'All slots except the first'] + $roles),
                            Select::make('to')->label('To')->options($roles)->native(false)->required(),
                        ])
                        ->action(function (array $data, Get $get, Set $set) {
                            $entries = (array) $get('entries');
                            $i = 0;
                            foreach ($entries as $k => $row) {
                                $match = match ($data['from']) {
                                    'all' => true,
                                    'notFirst' => $i > 0,
                                    default => ($row['ROLE'] ?? 'player') === $data['from'],
                                };
                                if ($match) {
                                    $entries[$k]['ROLE'] = $data['to'];
                                }
                                $i++;
                            }
                            $set('entries', $entries);
                        }),
                    Action::make('clearGrid')
                        ->label('Clear')
                        ->icon('tabler-trash')
                        ->color('danger')
                        ->requiresConfirmation()
                        ->modalDescription('Removes every slot from the grid. Nothing is written until you save.')
                        ->action(fn (Set $set) => $set('entries', [])),
                ])
                ->schema([
                    Repeater::make('entries')
                        ->hiddenLabel()
                        ->reorderable()
                        ->cloneable()
                        ->addActionLabel('Add an empty slot')
                        ->defaultItems(0)
                        ->table([
                            TableColumn::make('Select')->hiddenHeaderLabel()->width('3rem'),
                            TableColumn::make('Car'),
                            TableColumn::make('Skin'),
                            TableColumn::make('Slot type')->width('13rem'),
                            TableColumn::make('Driver name'),
                            TableColumn::make('Steam GUID'),
                        ])
                        ->schema([
                            Hidden::make('_extra'),
                            Checkbox::make('_selected')->hiddenLabel()->extraInputAttributes(['aria-label' => 'Select this slot']),
                            Select::make('MODEL')
                                ->hiddenLabel()
                                ->searchable()
                                ->native(false)
                                ->required()
                                ->live()
                                ->getSearchResultsUsing(fn (string $search) => collect($this->catalog()['cars'])
                                    ->filter(fn ($c) => str_contains(mb_strtolower($c['name'] . ' ' . $c['id'] . ' ' . ($c['brand'] ?? '')), mb_strtolower($search)))
                                    ->take(50)->mapWithKeys(fn ($c) => [$c['id'] => $c['name']])->all())
                                ->getOptionLabelUsing(fn ($value) => collect($this->catalog()['cars'])->firstWhere('id', $value)['name'] ?? ($value . ' (not installed)'))
                                ->afterStateUpdated(function (?string $state, Set $set, Get $get) {
                                    $skins = collect($this->catalog()['cars'])->firstWhere('id', $state)['skins'] ?? [];
                                    if (! in_array($get('SKIN'), $skins, true)) {
                                        $set('SKIN', $skins ? $skins[array_rand($skins)] : '');
                                    }
                                }),
                            Select::make('SKIN')
                                ->hiddenLabel()
                                ->options(function (Get $get) {
                                    $skins = collect($this->catalog()['cars'])->firstWhere('id', $get('MODEL'))['skins'] ?? [];
                                    $opts = array_combine($skins, $skins) ?: [];
                                    if ($get('SKIN') && ! isset($opts[$get('SKIN')])) {
                                        $opts[$get('SKIN')] = $get('SKIN');
                                    }

                                    return $opts;
                                }),
                            Select::make('ROLE')->hiddenLabel()->options($roles)->selectablePlaceholder(false)->default('player'),
                            TextInput::make('DRIVERNAME')->hiddenLabel()->maxLength(64),
                            TextInput::make('GUID')->hiddenLabel()->maxLength(64)->placeholder('Anyone'),
                        ]),
                ]),
        ]);
    }

    private function gridSummary(array $entries): string
    {
        $count = fn ($role) => collect($entries)->where('ROLE', $role)->count();
        $total = count($entries);
        if (! $total) {
            return 'No slots yet. Use "Add cars" to fill the grid.';
        }

        return sprintf('%d slots: %d players, %d AI, %d spectators.', $total, $count('player'), $count('auto') + $count('fixed'), $count('spectator'));
    }

    protected function weatherTab(): Tab
    {
        return Tab::make('Weather & time')->key('weather')->icon('tabler-cloud-rain')->schema([
            Section::make('Weather')->columns(3)->schema([
                Select::make('weatherId')
                    ->label('Weather')
                    ->native(false)
                    ->searchable()
                    ->required()
                    ->options(fn (Get $get) => $this->weatherOptions($get('weatherId')))
                    ->columnSpan(1),
                self::iniNumber('WEATHER_0.BASE_TEMPERATURE_AMBIENT', 'Air temperature (°C)'),
                self::iniNumber('WEATHER_0.BASE_TEMPERATURE_ROAD', 'Road is warmer by (°C)'),
                self::iniNumber('WEATHER_0.VARIATION_AMBIENT', 'Air temperature variation'),
                self::iniNumber('WEATHER_0.VARIATION_ROAD', 'Road temperature variation'),
                Grid::make(3)->columnSpanFull()->schema([
                    self::iniNumber('WEATHER_0.WIND_BASE_SPEED_MIN', 'Wind min (km/h)'),
                    self::iniNumber('WEATHER_0.WIND_BASE_SPEED_MAX', 'Wind max (km/h)'),
                    self::iniNumber('WEATHER_0.WIND_BASE_DIRECTION', 'Wind direction (°)'),
                ]),
            ]),
            Section::make('Rain')->columns(3)
                ->description('Needs Custom Shaders Patch on the players\' PCs. Nothing is installed on the server for this.')
                ->schema([
                    Toggle::make('rain.enabled')->label('Rain')->live()->columnSpanFull(),
                    TextInput::make('rain.intensity')->label('Intensity (0.1 – 1.0)')->numeric()->minValue(0.05)->maxValue(1)->step(0.05)->visible(fn (Get $get) => (bool) $get('rain.enabled')),
                    Toggle::make('rain.physics')->label('Wet-road physics (puddles, less grip)')->visible(fn (Get $get) => (bool) $get('rain.enabled')),
                    Toggle::make('rain.required')->label('Players must have rain support to join')->visible(fn (Get $get) => (bool) $get('rain.enabled')),
                ]),
            Section::make('Time of day')->columns(3)
                ->headerActions(collect(['06:30' => 'Sunrise', '12:00' => 'Noon', '19:00' => 'Sunset', '20:00' => 'Dusk', '22:00' => 'Night', '00:00' => 'Midnight'])
                    ->map(fn ($label, $time) => Action::make('time' . str_replace(':', '', $time))->label($label)->color('gray')->size('sm')->action(fn (Set $set) => $set('clock', $time)))
                    ->values()->all())
                ->schema([
                    TimePicker::make('clock')->label('In-game time')->seconds(false)->native(false)->required(),
                    TextInput::make('timeMult')->label('Time speed')->numeric()->minValue(0)->maxValue(60)->helperText('1 is real time; 10 makes a day pass in 2.4 hours.'),
                ]),
        ]);
    }

    private function weatherOptions(?string $current): array
    {
        $out = self::STOCK_WEATHER;
        foreach ($this->catalog()['weather'] as $w) {
            $out[$w['id']] = $w['raw_name'] ?? $w['name'];
        }
        if ($current && ! isset($out[$current])) {
            $out[$current] = $current;
        }

        return $out;
    }

    protected function aiTab(): Tab
    {
        $p = 'ai.params.';

        return Tab::make('AI traffic')->key('ai')->icon('tabler-route')->schema([
            Section::make('AI traffic')
                ->description('AssettoServer drives the slots marked as AI on the Cars & grid tab along the track\'s AI spline.')
                ->headerActions(collect(self::AI_PRESETS)->map(fn ($preset, $key) => Action::make('ai' . $key)
                    ->label($preset[0])->tooltip($preset[1])->color('gray')->size('sm')
                    ->action(function (Set $set, Get $get) use ($preset) {
                        $set('ai.params', array_merge((array) $get('ai.params'), $preset[2]));
                        $set('ai.enabled', true);
                        Notification::make()->title('Applied "' . $preset[0] . '"')->body('Save to write it to extra_cfg.yml.')->success()->send();
                    }))->values()->all())
                ->schema([
                    Toggle::make('ai.enabled')->label('AI traffic')->live(),
                    Text::make(fn (Get $get) => $this->aiReadiness($get))->color('gray'),
                    Grid::make(3)->visible(fn (Get $get) => (bool) $get('ai.enabled'))->schema([
                        TextInput::make('maxPlayerCount')->label('Max human players')->numeric()->minValue(0)
                            ->helperText('0 = no limit. Lower than the grid size keeps some cars for AI.'),
                        TextInput::make($p . 'MaxAiTargetCount')->label('Max AI cars in total')->numeric(),
                        TextInput::make($p . 'AiPerPlayerTargetCount')->label('AI cars per player')->numeric(),
                        TextInput::make($p . 'MaxSpeedKph')->label('Top speed (km/h)')->numeric(),
                        TextInput::make($p . 'RightLaneOffsetKph')->label('Slower in the right lane by (km/h)')->numeric(),
                        TextInput::make($p . 'MaxSpeedVariationPercent')->label('Speed variation (0–1)')->numeric()->step(0.01),
                        Toggle::make($p . 'TwoWayTraffic')->label('Traffic in both directions'),
                    ]),
                ]),
            Section::make('Spawning and spacing')->columns(3)->collapsible()->collapsed()
                ->visible(fn (Get $get) => (bool) $get('ai.enabled'))
                ->schema([
                    TextInput::make($p . 'PlayerRadiusMeters')->label('Keep AI within (m) of a player')->numeric(),
                    TextInput::make($p . 'PlayerPositionOffsetMeters')->label('Spawn ahead of players by (m)')->numeric(),
                    TextInput::make($p . 'PlayerAfkTimeoutSeconds')->label('Ignore AFK players after (s)')->numeric(),
                    TextInput::make($p . 'MinAiSafetyDistanceMeters')->label('Min gap between AI (m)')->numeric(),
                    TextInput::make($p . 'MaxAiSafetyDistanceMeters')->label('Max gap between AI (m)')->numeric(),
                    TextInput::make($p . 'MinSpawnDistancePoints')->label('Min spawn distance (spline points)')->numeric(),
                    TextInput::make($p . 'MaxSpawnDistancePoints')->label('Max spawn distance (spline points)')->numeric(),
                    TextInput::make($p . 'MaxPlayerDistanceToAiSplineMeters')->label('Max player distance from spline (m)')->numeric(),
                    TextInput::make($p . 'SplineHeightOffsetMeters')->label('Spline height offset (m)')->numeric()->step(0.01),
                ]),
        ]);
    }

    private function aiReadiness(Get $get): string
    {
        $track = collect($this->catalog()['tracks'])->firstWhere('id', $get('trackId'));
        $ai = collect((array) $get('entries'))->whereIn('ROLE', ['auto', 'fixed'])->count();

        return implode(' · ', [
            $track ? ($this->layoutHasAi($track, (string) $get('layout')) ? 'Track has an AI spline' : 'Track has no AI spline') : 'No track chosen',
            "$ai AI slots on the grid",
            $get('freeroam') ? 'Freeroam session' : 'Timed sessions',
        ]);
    }

    protected function pluginsTab(): Tab
    {
        return Tab::make('Plugins')->key('plugins')->icon('tabler-plug')->schema([
            Section::make('AssettoServer plugins')
                ->description('Ticked plugins are listed under EnablePlugins in extra_cfg.yml. The plugin files themselves must be in the server\'s plugins folder.')
                ->headerActions([
                    Action::make('suiteFreeroam')->label('Freeroam set')->color('gray')->size('sm')->action(fn (Get $get, Set $set) => $set('plugins', array_values(array_unique([...(array) $get('plugins'), 'RandomWeatherPlugin', 'FastTravelPlugin', 'AutoModerationPlugin', 'CustomCommandPlugin'])))),
                    Action::make('suiteWeather')->label('Weather set')->color('gray')->size('sm')->action(fn (Get $get, Set $set) => $set('plugins', array_values(array_unique([...(array) $get('plugins'), 'RandomWeatherPlugin', 'VotingWeatherPlugin', 'TimeDilationPlugin'])))),
                    Action::make('suiteModeration')->label('Moderation set')->color('gray')->size('sm')->action(fn (Get $get, Set $set) => $set('plugins', array_values(array_unique([...(array) $get('plugins'), 'AutoModerationPlugin', 'WordFilterPlugin', 'ReportPlugin', 'DiscordAuditPlugin'])))),
                    Action::make('suiteNone')->label('None')->color('gray')->size('sm')->action(fn (Set $set) => $set('plugins', [])),
                ])
                ->schema([
                    CheckboxList::make('plugins')
                        ->hiddenLabel()
                        ->searchable()
                        ->bulkToggleable()
                        ->columns(2)
                        ->options(fn () => collect($this->pluginCatalog())->map(fn ($p) => $p[0])->all())
                        ->descriptions(fn () => collect($this->pluginCatalog())->map(fn ($p) => $p[1])->all()),
                    TagsInput::make('newPlugins')
                        ->label('Add another plugin by name')
                        ->placeholder('e.g. MyCustomPlugin')
                        ->nestedRecursiveRules(['regex:/^[A-Za-z0-9_]+$/']),
                ]),
        ]);
    }

    /** @return array<string, array{0:string,1:string}> id => [label, description] */
    private function pluginCatalog(): array
    {
        $out = [];
        foreach (self::PLUGINS as $id => [$name, $group, $desc]) {
            $installed = in_array($id, $this->installedPlugins, true);
            $out[$id] = [$name, $group . ' · ' . $desc . ($installed ? ' Installed.' : '')];
        }
        foreach ($this->installedPlugins as $id) {
            $out[$id] ??= [$id, 'Found in the server\'s plugins folder.'];
        }
        foreach ((array) ($this->data['plugins'] ?? []) as $id) {
            $out[$id] ??= [$id, 'Listed in extra_cfg.yml.'];
        }

        return $out;
    }

    protected function advancedTab(): Tab
    {
        return Tab::make('Advanced')->key('advanced')->icon('tabler-code')->schema([
            Section::make('extra_cfg.yml')
                ->description('The AssettoServer config file. If you change it here, your text is saved as written and the AI traffic numbers from the other tabs are not applied to it.')
                ->schema([
                    CodeEditor::make('extraRawEdit')->hiddenLabel()->language(Language::Yaml),
                ]),
        ]);
    }

    /* ================================================================== saving */

    private function setMany(Set $set, string $prefix, array $values): void
    {
        foreach ($values as $k => $v) {
            $set($prefix . $k, $v);
        }
    }

    protected function getHeaderActions(): array
    {
        return LabeledActions::header([
            Action::make('save')
                ->label('Save')
                ->icon('tabler-device-floppy')
                ->keyBindings(['mod+s'])
                ->visible(fn () => $this->canWrite() && $this->loadError === null)
                ->action(fn () => $this->save()),
            Action::make('saveRestart')
                ->label('Save and restart')
                ->icon('tabler-reload')
                ->color('gray')
                ->visible(fn () => $this->canWrite() && $this->canRestart() && $this->loadError === null)
                ->requiresConfirmation()
                ->modalDescription('Players are disconnected while the server restarts.')
                ->action(fn () => $this->save(restart: true)),
            Action::make('reload')
                ->label('Reload')
                ->icon('tabler-refresh')
                ->color('gray')
                ->tooltip('Read the config files again and discard unsaved changes')
                ->action(function () {
                    Catalog::forget($this->acServer());
                    $this->acCatalog = null;
                    $this->loadConfig();
                }),
        ]);
    }

    public function save(bool $restart = false): void
    {
        abort_unless($this->canWrite(), 403);
        $state = $this->form->getState();
        $server = $this->acServer();

        try {
            $payload = $this->buildPayload($state);
            $warnings = (new ServerConfig(WingsClient::forServer($server), $server))->save($payload);
            PanelCache::forServer($server)->updateUsedCars(EntryList::models($payload['entries']));
            Catalog::forget($server);
        } catch (\Throwable $e) {
            report($e);
            Notification::make()->title('Not saved')
                ->body($e instanceof \InvalidArgumentException || $e instanceof \RuntimeException ? $e->getMessage() : 'The game server node did not accept the files (' . class_basename($e) . ').')
                ->danger()->persistent()->send();

            return;
        }

        // Content Manager download links follow the new track / cars / weather (see AcLinksPage).
        $links = CmLinks::for($server);
        if ($links->isEnabled() && S3Content::fromConfig()->configured()) {
            if ($restart) {
                try {
                    // Write the new links now (only a bucket listing), so the restart below already serves them.
                    $links->run(WingsClient::forServer($server), S3Content::fromConfig());
                    $links->patchState(['restartNeeded' => false]);
                } catch (\Throwable $e) {
                    report($e);
                }
            }
            CmLinks::queue($server);   // also refreshes the list on the "Download links" page
        }

        if ($restart) {
            try {
                WingsClient::forServer($server)->power('restart');
            } catch (\Throwable $e) {
                report($e);
                $warnings[] = 'The restart command was not accepted by the node.';
            }
        }

        Notification::make()
            ->title($restart ? 'Saved, restarting the server' : 'Saved')
            ->body($warnings ? implode("\n", $warnings) : ($restart ? null : 'Restart the server to apply the changes.'))
            ->status($warnings ? 'warning' : 'success')
            ->persistent((bool) $warnings)
            ->send();

        $this->loadConfig();
    }

    /** Turns the form state into the payload ServerConfig::save() expects (the same shape the old page sent). */
    protected function buildPayload(array $state): array
    {
        $ini = $this->ini;
        foreach ((array) ($state['server'] ?? []) as $section => $pairs) {
            foreach ((array) $pairs as $key => $value) {
                if ($value === null || $value === '') {
                    if (array_key_exists($key, $ini[$section] ?? [])) {
                        $ini[$section][$key] = '';
                    }

                    continue;
                }
                $ini[$section][$key] = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
            }
        }
        $S = &$ini['SERVER'];

        // Track
        $S['TRACK'] = ServerConfig::cleanTrackName((string) ($state['trackId'] ?? ''));
        $layout = (string) ($this->data['layout'] ?? $state['layout'] ?? '');   // hidden (so not in $state) when the track has one layout
        $S['CONFIG_TRACK'] = $layout === self::DEFAULT_LAYOUT ? '' : $layout;

        // Grid: the entry list decides which cars are allowed.
        $entries = array_values(array_map(fn ($r) => self::rowToEntry($r), (array) ($state['entries'] ?? [])));
        $entries = array_values(array_filter($entries, fn ($e) => $e['MODEL'] !== ''));
        if ($entries) {
            $S['CARS'] = implode(';', EntryList::models($entries));
        }

        // Time of day: SUN_ANGLE for vanilla, _time=/_mult= for WeatherFX.
        [$h, $m] = array_map('intval', explode(':', substr((string) ($state['clock'] ?? '13:00'), 0, 5)) + [0, 0]);
        $seconds = $h * 3600 + $m * 60;
        if ($h === 0 && $m === 0) {
            $S['SUN_ANGLE'] = '-180';
        } else {
            $angle = (int) round(($h + $m / 60 - 13) * 16);
            $angle = $angle > 180 ? $angle - 360 : ($angle < -180 ? $angle + 360 : $angle);
            $S['SUN_ANGLE'] = (string) $angle;
        }
        $mult = trim((string) ($state['timeMult'] ?? ''));
        if ($mult !== '' && ($mult !== '1' || array_key_exists('TIME_OF_DAY_MULT', $S))) {
            $S['TIME_OF_DAY_MULT'] = $mult;
        }

        // Session
        $freeroam = (bool) ($state['freeroam'] ?? false);
        if (! $freeroam && (string) ($ini['PRACTICE']['TIME'] ?? '') === '9999') {
            $ini['PRACTICE']['TIME'] = '60';
            if (strtolower((string) ($ini['PRACTICE']['NAME'] ?? '')) === 'freeroam') {
                $ini['PRACTICE']['NAME'] = 'Practice';
            }
        }
        unset($S);

        // Weather and rain
        $rain = (array) ($state['rain'] ?? []);
        $rainOn = (bool) ($rain['enabled'] ?? false);
        $graphics = (string) ($state['weatherId'] ?? '3_clear') ?: '3_clear';
        if ($rainOn) {
            $graphics .= '_type=8';
        }
        $graphics .= '_time=' . $seconds;
        if ($mult !== '') {
            $graphics .= '_mult=' . $mult;
        }
        $ini['WEATHER_0']['GRAPHICS'] = $graphics;

        $csp = $this->csp;
        if ($rainOn) {
            $csp['RAIN_PREVIEW'] = [
                'INTENSITY' => (string) max(0.05, min(1, (float) ($rain['intensity'] ?? 1))),
                'REQUIRED' => ! empty($rain['required']) ? '1' : '0',
                'WITH_PHYSICS' => ! empty($rain['physics']) ? '1' : '0',
            ];
        } else {
            unset($csp['RAIN_PREVIEW']);
        }

        // Plugins
        $plugins = array_values(array_unique(array_filter(array_merge(
            (array) ($state['plugins'] ?? []),
            array_filter((array) ($state['newPlugins'] ?? []), fn ($p) => preg_match('/^[A-Za-z0-9_]+$/', (string) $p))
        ))));

        // extra_cfg.yml: edited by hand -> keep the text; otherwise update the parsed tree (or the raw text) from the form.
        $aiOn = (bool) ($state['ai']['enabled'] ?? false);
        // Read from the full form state: the AI fields are hidden (and so left out of $state) while AI is off.
        $params = self::cleanAiParams((array) ($this->data['ai']['params'] ?? $state['ai']['params'] ?? []));
        $edited = str_replace("\r\n", "\n", (string) ($state['extraRawEdit'] ?? '')) !== str_replace("\r\n", "\n", $this->extraRaw);
        if ($edited) {
            $extra = ['mode' => 'raw', 'raw' => (string) $state['extraRawEdit']];
        } elseif ($this->extraTreeJson !== null && ($tree = json_decode($this->extraTreeJson, false)) instanceof \stdClass) {
            if ($aiOn || isset($tree->AiParams)) {
                $tree->AiParams = (object) array_merge((array) ($tree->AiParams ?? []), $params);
            }
            if ($rainOn) {
                $tree->EnableWeatherFx = true;
            }
            $extra = ['mode' => 'tree', 'treeJson' => json_encode($tree)];
        } else {
            $raw = $this->extraRaw;
            if ($raw === '' && $aiOn) {
                $raw = "EnableAi: true\nUseSteamAuth: false\n";
            }
            $extra = ['mode' => 'raw', 'raw' => self::setRawAiParams($raw, $aiOn ? $params : [])];
        }

        return [
            'server' => $ini,
            'entries' => $entries,
            'csp' => $csp,
            'welcomeText' => (string) ($state['welcomeText'] ?? ''),
            'rainEnabled' => $rainOn,
            'rainWithPhysics' => ! empty($rain['physics']),
            'extra' => $extra,
            'bypassTrackChecksums' => ($ini['SERVER']['BYPASS_TRACK_CHECKSUMS'] ?? '0') === '1',
            'bypassCarChecksums' => ($ini['SERVER']['BYPASS_CAR_CHECKSUMS'] ?? '0') === '1',
            'aiEnabled' => $aiOn,
            'useSteamAuth' => (bool) ($state['useSteamAuth'] ?? false),
            'maxPlayerCount' => max(0, (int) ($state['maxPlayerCount'] ?? 0)),
            'plugins' => $plugins,
            'freeroam' => $freeroam,
        ];
    }

    /** Numbers as numbers, booleans as booleans, unknown keys dropped (AssettoServer refuses unknown AiParams). */
    private static function cleanAiParams(array $params): array
    {
        $out = [];
        foreach (self::AI_DEFAULTS as $k => $default) {
            $v = $params[$k] ?? $default;
            $out[$k] = is_bool($default) ? (bool) $v : (is_numeric($v) ? $v + 0 : $default);
        }

        return $out;
    }

    /** Writes AiParams values into raw YAML text (used when the file could not be parsed into a tree). */
    private static function setRawAiParams(string $raw, array $params): string
    {
        $raw = preg_replace('/^[ \t]*(?:Aggression|Consistency):[ \t]*[^\r\n]*\r?\n?/mi', '', $raw) ?? $raw;
        foreach ($params as $k => $v) {
            $val = is_bool($v) ? ($v ? 'true' : 'false') : (string) $v;
            $re = '/^([ \t]*' . preg_quote($k, '/') . ':\s*)[^\r\n]+/mi';
            if (preg_match($re, $raw)) {
                $raw = preg_replace($re, '${1}' . $val, $raw) ?? $raw;
            } elseif (preg_match('/^AiParams:\s*$/m', $raw)) {
                $raw = preg_replace('/^AiParams:\s*$/m', "AiParams:\n  $k: $val", $raw, 1) ?? $raw;
            } else {
                $raw = rtrim($raw) . "\nAiParams:\n  $k: $val\n";
            }
        }

        return $raw;
    }
}
