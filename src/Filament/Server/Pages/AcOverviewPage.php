<?php

namespace AcManager\Filament\Server\Pages;

use AcManager\Filament\Server\Pages\Concerns\InteractsWithAcServer;
use AcManager\Services\ServerConfig;
use AcManager\Services\WingsClient;
use AcManager\Support\LabeledActions;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

/** AC Overview: what the server is set up to run, whether it can start, and where to change things. */
class AcOverviewPage extends Page
{
    use InteractsWithAcServer;

    protected string $view = 'assetto-corsa-manager::overview';

    protected static ?string $slug = 'ac-overview';

    protected static ?int $navigationSort = 39;

    protected static string|\BackedEnum|null $navigationIcon = 'tabler-steering-wheel';

    /** Everything the view shows, worked out once in mount(). */
    public array $summary = [];

    public ?string $loadError = null;

    public static function getNavigationLabel(): string
    {
        return 'AC Overview';
    }

    public function getTitle(): string
    {
        return $this->summary['name'] ?? 'Assetto Corsa';
    }

    public function getSubheading(): ?string
    {
        return 'Assetto Corsa server overview';
    }

    public function mount(): void
    {
        $server = $this->acServer();
        $this->summary = ['name' => $server->name];

        try {
            $config = (new ServerConfig(WingsClient::forServer($server), $server))->read();
        } catch (\Throwable $e) {
            report($e);
            $this->loadError = 'The game server node did not answer (' . class_basename($e) . '). Settings and content cannot be shown until it is reachable again.';

            return;
        }

        $catalog = $this->catalog();
        $ini = is_array($config['server']) ? $config['server'] : [];
        $S = $ini['SERVER'] ?? [];
        $entries = $config['entries'] ?? [];
        $extra = $config['extra'] ?? [];
        $tree = $extra['tree'] ?? null;

        $trackId = ServerConfig::cleanTrackName((string) ($S['TRACK'] ?? ''));
        $layoutId = (string) ($S['CONFIG_TRACK'] ?? '');
        $track = collect($catalog['tracks'])->firstWhere('id', $trackId);
        $layout = $track ? (collect($track['layouts'])->firstWhere('id', $layoutId) ?? $track['layouts'][0] ?? null) : null;

        $carIds = collect($catalog['cars'])->pluck('id')->all();
        $gridCars = array_values(array_unique(array_filter(array_merge(
            ServerConfig::normalizeCarList((string) ($S['CARS'] ?? '')),
            array_map(fn ($e) => (string) ($e['MODEL'] ?? ''), $entries)
        ))));
        $missingCars = array_values(array_diff($gridCars, $carIds));

        $players = $ai = $spectators = 0;
        foreach ($entries as $e) {
            if (($e['SPECTATOR_MODE'] ?? '0') === '1') {
                $spectators++;
            } elseif (! empty($e['AI']) && $e['AI'] !== 'none') {
                $ai++;
            } else {
                $players++;
            }
        }

        $aiEnabled = is_object($tree) ? ! empty($tree->EnableAi) : (bool) preg_match('/^[ \t]*EnableAi:\s*true/mi', (string) ($extra['raw'] ?? ''));
        $hasSpline = $layout ? ! empty($layout['hasAi']) : ($track ? ! empty($track['hasAi']) : false);

        $graphics = (string) ($ini['WEATHER_0']['GRAPHICS'] ?? '');
        $weatherId = preg_replace('/(_type=\d+|_time=[^_\s]+|_mult=[^_\s]+).*$/i', '', $graphics) ?: '3_clear';
        $weather = collect($catalog['weather'])->firstWhere('id', $weatherId);

        $this->summary = [
            'name' => (string) ($S['NAME'] ?? $server->name),
            'track' => $track ? ($layout['name'] ?? $track['name']) : ($trackId ?: null),
            'trackInstalled' => (bool) $track,
            'trackId' => $trackId,
            'trackMeta' => $layout ? implode(' · ', array_filter([$layout['city'] ?? '', $layout['country'] ?? '', $layout['length'] ?? ''])) : '',
            'trackThumb' => $track ? $this->thumb($this->trackThumbPath($track, $layoutId)) : null,
            'slots' => count($entries),
            'maxClients' => (int) ($S['MAX_CLIENTS'] ?? 0),
            'players' => $players,
            'ai' => $ai,
            'spectators' => $spectators,
            'gridCars' => collect($gridCars)->map(fn ($id) => collect($catalog['cars'])->firstWhere('id', $id)['name'] ?? $id)->all(),
            'weather' => $weather['raw_name'] ?? ucwords(str_replace('_', ' ', preg_replace('/^\d+_/', '', $weatherId))),
            'rain' => (bool) preg_match('/_type=\d+/i', $graphics) || ! empty(((array) $config['csp'])['RAIN_PREVIEW'] ?? null),
            'clock' => self::clock($graphics, $S['SUN_ANGLE'] ?? null),
            'temp' => $ini['WEATHER_0']['BASE_TEMPERATURE_AMBIENT'] ?? null,
            'aiEnabled' => $aiEnabled,
            'freeroam' => (string) ($ini['PRACTICE']['TIME'] ?? '') === '9999',
            'cars' => count($catalog['cars']),
            'tracks' => count($catalog['tracks']),
            'weatherCount' => count($catalog['weather']),
            'httpPort' => (int) ($S['HTTP_PORT'] ?? $config['defaultHttpPort'] ?? 0),
            'udpPort' => (int) ($S['UDP_PORT'] ?? $config['defaultUdpPort'] ?? 0),
            'serverIp' => (string) ($config['serverIp'] ?? ''),
        ];

        $this->summary['checks'] = [
            [
                'ok' => count($catalog['tracks']) > 0 && count($catalog['cars']) > 0,
                'label' => 'Cars and tracks are installed',
                'detail' => count($catalog['cars']) . ' cars, ' . count($catalog['tracks']) . ' tracks on the server.',
                'fix' => 'Upload content', 'url' => AcModsPage::getUrl(),
            ],
            [
                'ok' => (bool) $track,
                'label' => 'A track is chosen',
                'detail' => $track ? $this->summary['track'] : ($trackId ? "The configured track \"$trackId\" is not installed." : 'No track is selected.'),
                'fix' => 'Choose a track', 'url' => AcSetupPage::getUrl(['tab' => 'track']),
            ],
            [
                'ok' => count($entries) > 0 && ! $missingCars,
                'label' => 'The grid has cars that are installed',
                'detail' => $missingCars
                    ? 'Not installed: ' . implode(', ', array_slice($missingCars, 0, 6)) . (count($missingCars) > 6 ? ' and ' . (count($missingCars) - 6) . ' more' : '') . '.'
                    : (count($entries) ? count($entries) . ' slots configured.' : 'The entry list is empty, so nobody can join.'),
                'fix' => 'Set up the grid', 'url' => AcSetupPage::getUrl(['tab' => 'cars']),
            ],
        ];
        if ($aiEnabled) {
            $this->summary['checks'][] = [
                'ok' => $hasSpline && $ai > 0,
                'label' => 'AI traffic can spawn',
                'detail' => ! $hasSpline ? 'AI traffic is on, but this track layout has no AI spline (fast_lane.ai).' : ($ai ? "$ai AI slots." : 'AI traffic is on, but no slots are set to AI.'),
                'fix' => 'AI settings', 'url' => AcSetupPage::getUrl(['tab' => 'ai']),
            ];
        }
    }

    /** In-game time from the WeatherFX _time= value (seconds after midnight) or, failing that, SUN_ANGLE. */
    public static function clock(string $graphics, mixed $sunAngle): ?string
    {
        if (preg_match('/_time=(\d+)/i', $graphics, $m) && (int) $m[1] < 86400) {
            $sec = (int) $m[1];
        } elseif (is_numeric($sunAngle)) {
            $h = fmod(((float) $sunAngle / 16) + 13 + 48, 24);
            $sec = abs((float) $sunAngle) === 180.0 ? 0 : (int) round($h * 3600);
        } else {
            return null;
        }

        return sprintf('%02d:%02d', intdiv($sec, 3600) % 24, intdiv($sec % 3600, 60));
    }

    public function joinUrl(): ?string
    {
        $ip = $this->summary['serverIp'] ?? '';
        $port = $this->summary['httpPort'] ?? 0;

        return $ip && $port ? 'https://acstuff.ru/s/q:race/online/join?ip=' . rawurlencode($ip) . '&httpPort=' . $port : null;
    }

    protected function getHeaderActions(): array
    {
        return LabeledActions::header([
            Action::make('join')
                ->label('Join in Content Manager')
                ->icon('tabler-player-play')
                ->url(fn () => $this->joinUrl(), shouldOpenInNewTab: true)
                ->visible(fn () => $this->joinUrl() !== null),
            Action::make('copyJoin')
                ->label('Copy join link')
                ->icon('tabler-copy')
                ->color('gray')
                ->visible(fn () => $this->joinUrl() !== null)
                ->alpineClickHandler(fn () => 'window.navigator.clipboard.writeText(' . json_encode($this->joinUrl()) . '); $tooltip(' . json_encode('Copied') . ', { timeout: 1500 })'),
            Action::make('restart')
                ->label('Restart server')
                ->icon('tabler-reload')
                ->color('gray')
                ->visible(fn () => $this->canRestart())
                ->requiresConfirmation()
                ->modalDescription('Players are disconnected while the server restarts.')
                ->action(function () {
                    try {
                        WingsClient::forServer($this->acServer())->power('restart');
                        Notification::make()->title('Restarting the server')->success()->send();
                    } catch (\Throwable $e) {
                        report($e);
                        Notification::make()->title('Restart failed')->body('The game server node did not answer.')->danger()->send();
                    }
                }),
        ]);
    }

    /** Shortcut cards at the bottom of the page. */
    public function sections(): array
    {
        return [
            ['icon' => 'tabler-server', 'title' => 'Server', 'text' => 'Name, passwords, ports, session and rules.', 'url' => AcSetupPage::getUrl(['tab' => 'server'])],
            ['icon' => 'tabler-road', 'title' => 'Track', 'text' => 'Choose the track, layout and grip.', 'url' => AcSetupPage::getUrl(['tab' => 'track'])],
            ['icon' => 'tabler-car', 'title' => 'Cars & grid', 'text' => 'Which cars, how many slots, skins and AI slots.', 'url' => AcSetupPage::getUrl(['tab' => 'cars'])],
            ['icon' => 'tabler-cloud-rain', 'title' => 'Weather & time', 'text' => 'Weather, rain, temperature and time of day.', 'url' => AcSetupPage::getUrl(['tab' => 'weather'])],
            ['icon' => 'tabler-route', 'title' => 'AI traffic', 'text' => 'Turn AI traffic on and tune how it drives.', 'url' => AcSetupPage::getUrl(['tab' => 'ai'])],
            ['icon' => 'tabler-plug', 'title' => 'Plugins', 'text' => 'AssettoServer plugins to load.', 'url' => AcSetupPage::getUrl(['tab' => 'plugins'])],
            ['icon' => 'tabler-packages', 'title' => 'Content', 'text' => 'Upload and delete cars, tracks and weather.', 'url' => AcModsPage::getUrl()],
        ];
    }
}
