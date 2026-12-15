<?php

namespace AcManager\Filament\Server\Pages;

use AcManager\Filament\Server\Pages\Concerns\InteractsWithAcServer;
use AcManager\Services\Catalog;
use AcManager\Services\CmLinks;
use AcManager\Services\ContentJobs;
use AcManager\Services\ModCatalog;
use AcManager\Services\ModInstaller;
use AcManager\Services\PanelCache;
use AcManager\Services\S3Content;
use AcManager\Services\ServerConfig;
use AcManager\Services\WingsClient;
use AcManager\Support\EntryList;
use AcManager\Support\Fs;
use AcManager\Support\LabeledActions;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Resources\Concerns\HasTabs;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Livewire\Attributes\Url;

/**
 * AC Content: upload cars, tracks, skins and weather (archives or plain folders), review what was found,
 * install it, and manage what is already on the server.
 */
class AcModsPage extends Page implements HasTable
{
    use HasTabs;
    use InteractsWithAcServer;
    use InteractsWithTable;

    protected static ?string $slug = 'ac-mods';

    protected static ?int $navigationSort = 40;

    protected static string|\BackedEnum|null $navigationIcon = 'tabler-packages';

    #[Url(as: 'tab')]
    public ?string $activeTab = null;

    /** Upload / install jobs shown on the page: list of ['id' => ..., 'name' => ..., 'seen' => last phase handled]. */
    public array $jobs = [];

    public static function getNavigationLabel(): string
    {
        return 'AC Content';
    }

    public function getTitle(): string
    {
        return 'Assetto Corsa Content';
    }

    public function getSubheading(): ?string
    {
        return 'Upload cars, tracks, skins and weather, then manage what is installed on the server.';
    }

    public function mount(): void
    {
        $this->loadDefaultActiveTab();
        if (! in_array($this->activeTab, ['cars', 'tracks', 'weather'], true)) {
            $this->activeTab = 'cars';
        }

        // Pick up jobs that are still running or waiting for review, e.g. after a page reload.
        $store = ContentJobs::for($this->acServer())->store();
        $base = ContentJobs::for($this->acServer())->base() . '/jobs';
        foreach (glob($base . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $id = basename($dir);
            try {
                $job = $store->get($id);
            } catch (\InvalidArgumentException) {
                continue;
            }
            if ($job && in_array($job['phase'] ?? '', ['queued', 'extracting', 'ready', 'installing'], true)) {
                $this->jobs[] = ['id' => $id, 'name' => (string) ($job['name'] ?? 'Upload'), 'seen' => (string) $job['phase'], 'created' => (int) ($job['created'] ?? 0)];
            }
        }
        usort($this->jobs, fn ($a, $b) => $b['created'] <=> $a['created']);
    }

    public function getDefaultActiveTab(): string|int|null
    {
        return 'cars';
    }

    /** @return array<string, Tab> */
    public function getTabs(): array
    {
        $c = $this->catalog();

        return [
            'cars' => Tab::make('cars')->label('Cars')->icon('tabler-car')->badge(count($c['cars'])),
            'tracks' => Tab::make('tracks')->label('Tracks')->icon('tabler-road')->badge(count($c['tracks'])),
            'weather' => Tab::make('weather')->label('Weather')->icon('tabler-cloud')->badge(count($c['weather'])),
        ];
    }

    public function updatedActiveTab(): void
    {
        $this->resetTable();
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            View::make('assetto-corsa-manager::content.uploader')
                ->viewData(fn () => [
                    'canWrite' => $this->canWrite(),
                    'base' => $this->apiBase(),
                    'maxLabel' => ModInstaller::maxLabel(),
                    'maxBytes' => ModInstaller::maxBytes(),
                ]),
            View::make('assetto-corsa-manager::content.jobs')
                ->viewData(fn () => ['jobRows' => $this->jobRows()]),
            Text::make(fn () => $this->acCatalogError)
                ->color('danger')
                ->visible(fn () => $this->catalog() && $this->acCatalogError !== null),
            $this->getTabsContentComponent(),
            EmbeddedTable::make(),
        ]);
    }

    /* ------------------------------------------------------------------ installed content table */

    public function table(Table $table): Table
    {
        return $table
            ->records(function (?string $search, int $page, int $recordsPerPage): LengthAwarePaginator {
                $rows = $this->rows();
                if ($search) {
                    $needle = mb_strtolower($search);
                    $rows = array_filter($rows, fn ($r) => str_contains(mb_strtolower($r['name'] . ' ' . $r['id'] . ' ' . $r['detail']), $needle));
                }

                return new LengthAwarePaginator(array_slice($rows, ($page - 1) * $recordsPerPage, $recordsPerPage, true), count($rows), $recordsPerPage, $page);
            })
            ->paginated([25, 50, 100])
            ->defaultPaginationPageOption(25)
            ->searchable()
            ->columns([
                ImageColumn::make('thumb')
                    ->label('')
                    ->state(fn (array $record) => $this->thumb($record['thumb']))
                    ->imageHeight(40)
                    ->width('5rem')
                    ->visible(fn () => $this->showImages()),
                TextColumn::make('name')
                    ->label('Name')
                    ->weight('medium')
                    ->description(fn (array $record) => $record['id'] !== $record['name'] ? $record['id'] : null)
                    ->searchable(),
                TextColumn::make('detail')
                    ->label(fn () => match ($this->activeTab) {
                        'tracks' => 'Location',
                        'weather' => '',
                        default => 'Brand / class',
                    })
                    ->color('gray')
                    ->visible(fn () => $this->activeTab !== 'weather'),
                TextColumn::make('count')
                    ->label(fn () => $this->activeTab === 'tracks' ? 'Layouts' : 'Skins')
                    ->alignEnd()
                    ->visible(fn () => $this->activeTab !== 'weather'),
                TextColumn::make('flags')
                    ->label('')
                    ->badge()
                    ->color(fn (string $state) => match ($state) {
                        'On the grid' => 'success',
                        'AI ready' => 'info',
                        'LAN link' => 'warning',
                        default => 'gray',
                    })
                    ->separator(','),
            ])
            ->recordActions([
                Action::make('delete')
                    ->label('Delete')
                    ->icon('tabler-trash')
                    ->color('danger')
                    ->iconButton()
                    ->tooltip('Delete from server')
                    ->visible(fn () => $this->canDelete())
                    ->requiresConfirmation()
                    ->modalHeading(fn (array $record) => 'Delete ' . $record['name'] . '?')
                    ->modalDescription(fn (array $record) => in_array('On the grid', $record['flags'], true)
                        ? 'This car is used in the entry list. The server will not start until you remove it there or upload it again.'
                        : 'The folder ' . $record['root'] . '/' . $record['id'] . ' is removed from the game server.')
                    ->action(fn (array $record) => $this->deleteItems([$record])),
            ])
            // Ticked rows can be on other table pages, so look them up in the whole list.
            // "Select all" covers the rows on the current page and reports only what was unticked again.
            ->resolveSelectedRecordsUsing(fn (array $keys, array $deselectedKeys, bool $isTrackingDeselectedKeys): Collection => $isTrackingDeselectedKeys
                ? collect($this->getTableRecords()->items())->except($deselectedKeys)
                : collect($this->rows())->only($keys))
            ->toolbarActions(LabeledActions::header([
                BulkAction::make('addToGrid')
                    ->label('Add to grid')
                    ->icon('tabler-plus')
                    ->visible(fn () => $this->activeTab === 'cars' && $this->canWrite())
                    ->modalHeading('Add the selected cars to the grid')
                    ->modalDescription('The slots are added to the entry list on the server right away. Restart the server to apply them.')
                    ->modalSubmitActionLabel('Add')
                    ->schema([
                        TextInput::make('qty')->label('Slots per car')->integer()->minValue(1)->maxValue(200)->default(1)->required(),
                        Select::make('role')->label('Slot type')->options(EntryList::ROLES)->default('player')->native(false)->selectablePlaceholder(false)->required(),
                        Select::make('skins')->label('Skins')->options(['random' => 'Random', 'first' => 'First skin'])->default('random')->native(false)->selectablePlaceholder(false)->required(),
                    ])
                    ->action(fn (Collection $records, array $data) => $this->addToGrid($records, $data))
                    ->deselectRecordsAfterCompletion(),
                BulkAction::make('removeFromGrid')
                    ->label('Remove from grid')
                    ->icon('tabler-minus')
                    ->color('gray')
                    ->visible(fn () => $this->activeTab === 'cars' && $this->canWrite())
                    ->requiresConfirmation()
                    ->modalDescription('Every grid slot with one of the selected cars is removed from the entry list. The cars stay installed.')
                    ->action(fn (Collection $records) => $this->removeFromGrid($records))
                    ->deselectRecordsAfterCompletion(),
                BulkAction::make('useLanLink')
                    ->label('Use LAN link')
                    ->icon('tabler-home-link')
                    ->color('gray')
                    ->visible(fn () => $this->canSwitchLinks() && CmLinks::lanPanelUrl() !== '')
                    ->requiresConfirmation()
                    ->modalDescription('Only players on your own network can download the selected items after this. Everyone else needs the public link.')
                    ->action(fn (Collection $records) => $this->switchLinks($records, true))
                    ->deselectRecordsAfterCompletion(),
                BulkAction::make('usePublicLink')
                    ->label('Use public link')
                    ->icon('tabler-world')
                    ->color('gray')
                    ->visible(fn () => $this->canSwitchLinks())
                    ->action(fn (Collection $records) => $this->switchLinks($records, false))
                    ->deselectRecordsAfterCompletion(),
                BulkAction::make('deleteSelected')
                    ->label('Delete selected')
                    ->icon('tabler-trash')
                    ->color('danger')
                    ->visible(fn () => $this->canDelete())
                    ->requiresConfirmation()
                    ->modalDescription('The selected folders are removed from the game server.')
                    ->action(fn (Collection $records) => $this->deleteItems($records->values()->all()))
                    ->deselectRecordsAfterCompletion(),
            ]))
            ->emptyStateIcon('tabler-package-off')
            ->emptyStateHeading(fn () => 'No ' . ($this->activeTab ?? 'cars') . ' installed')
            ->emptyStateDescription('Drop archives or folders in the upload box above.');
    }

    /** Table rows for the active tab, keyed by folder name. */
    protected function rows(): array
    {
        $c = $this->catalog();
        $lan = CmLinks::lanPanelUrl() !== '' ? CmLinks::for($this->acServer())->lanItems() : [];
        $lanFlag = fn (string $kind, string $id) => in_array(CmLinks::itemKey($kind, $id), $lan, true) ? ['LAN link'] : [];
        $rows = [];
        switch ($this->activeTab) {
            case 'tracks':
                foreach ($c['tracks'] as $t) {
                    $l = $t['layouts'][0] ?? [];
                    $rows[$t['id']] = [
                        'kind' => 'track', 'root' => 'content/tracks', 'id' => $t['id'], 'name' => $t['name'],
                        'detail' => implode(', ', array_filter([$l['city'] ?? '', $l['country'] ?? '', $l['length'] ?? ''])),
                        'count' => count($t['layouts'] ?? []),
                        'thumb' => $this->trackThumbPath($t),
                        'flags' => [...(! empty($t['hasAi']) ? ['AI ready'] : []), ...$lanFlag('tracks', $t['id'])],
                    ];
                }
                break;
            case 'weather':
                foreach ($c['weather'] as $w) {
                    $rows[$w['id']] = [
                        'kind' => 'weather', 'root' => 'content/weather', 'id' => $w['id'], 'name' => $w['raw_name'] ?? $w['name'],
                        'detail' => '', 'count' => '', 'thumb' => $w['preview'] ?? null, 'flags' => $lanFlag('weather', $w['id']),
                    ];
                }
                break;
            default:
                foreach ($c['cars'] as $car) {
                    $rows[$car['id']] = [
                        'kind' => 'car', 'root' => 'content/cars', 'id' => $car['id'], 'name' => $car['name'],
                        'detail' => implode(' · ', array_filter([$car['brand'] ?? '', $car['class'] ?? ''])),
                        'count' => count($car['skins'] ?? []),
                        'thumb' => $this->carThumbPath($car),
                        'flags' => [...(in_array($car['id'], $c['usedCars'], true) ? ['On the grid'] : []), ...$lanFlag('cars', $car['id'])],
                    ];
                }
        }

        return $rows;
    }

    protected function addToGrid(Collection $records, array $data): void
    {
        $ids = $records->pluck('id')->all();
        $cars = array_values(array_filter($this->catalog()['cars'], fn ($car) => in_array($car['id'], $ids, true)));
        $role = isset(EntryList::ROLES[$data['role'] ?? '']) ? $data['role'] : 'player';
        $new = EntryList::newSlots($cars, (int) ($data['qty'] ?? 1), $role, (string) ($data['skins'] ?? 'random'));
        $this->changeGrid(fn (array $slots) => [...$slots, ...$new], 'Added ' . count($new) . ' slots to the grid');
    }

    protected function removeFromGrid(Collection $records): void
    {
        $ids = $records->pluck('id')->all();
        $this->changeGrid(fn (array $slots) => array_filter($slots, fn ($slot) => ! in_array($slot['MODEL'] ?? '', $ids, true)), 'Removed the selected cars from the grid');
    }

    /** Writes a grid change to the server and lets the pages and download links follow. */
    protected function changeGrid(callable $change, string $done): void
    {
        abort_unless($this->canWrite(), 403);
        $server = $this->acServer();
        try {
            $result = (new ServerConfig(WingsClient::forServer($server), $server))->updateGrid($change);
        } catch (\Throwable $e) {
            $ours = $e::class === \RuntimeException::class || $e::class === \InvalidArgumentException::class;
            if (! $ours) {
                report($e);
            }
            Notification::make()->title('Grid not changed')
                ->body($ours ? $e->getMessage() : 'The game server node did not accept the request (' . class_basename($e) . ').')
                ->danger()->send();

            return;
        }
        PanelCache::forServer($server)->updateUsedCars(EntryList::models($result['slots']));
        $this->acCatalog = null;
        CmLinks::queue($server);
        $this->resetTable();
        Notification::make()->title($done)
            ->body(implode("\n", [...$result['warnings'], 'Restart the server to apply the changes.']))
            ->status($result['warnings'] ? 'warning' : 'success')->send();
    }

    protected function canSwitchLinks(): bool
    {
        return $this->canWrite() && S3Content::fromConfig()->configured();
    }

    /** Switches the Content Manager download link of the selected items between the LAN and the public address. */
    protected function switchLinks(Collection $records, bool $lan): void
    {
        abort_unless($this->canSwitchLinks() && (! $lan || CmLinks::lanPanelUrl() !== ''), 403);
        $folder = ['car' => 'cars', 'track' => 'tracks', 'weather' => 'weather'];
        $links = CmLinks::for($this->acServer());
        $links->setLan($records->map(fn (array $r) => CmLinks::itemKey($folder[$r['kind']], (string) $r['id']))->values()->all(), $lan);
        $queued = CmLinks::queue($this->acServer());
        $this->resetTable();
        Notification::make()
            ->title($records->count() . ($records->count() === 1 ? ' item uses' : ' items use') . ($lan ? ' the LAN link' : ' the public link'))
            ->body($queued ? 'Restart the server when the links are updated, so players get the new address.' : 'Download links are off for this server. The choice is used once you turn them on.')
            ->success()->send();
    }

    /** @param  list<array>  $records */
    protected function deleteItems(array $records): void
    {
        abort_unless($this->canDelete(), 403);
        $server = $this->acServer();
        $byRoot = [];
        foreach ($records as $r) {
            $name = (string) ($r['id'] ?? '');
            $root = (string) ($r['root'] ?? '');
            if ($name !== '' && Fs::safeName($name) === $name && in_array($root, ['content/cars', 'content/tracks', 'content/weather'], true)) {
                $byRoot[$root][] = $r;
            }
        }

        try {
            $wings = WingsClient::forServer($server);
            $cache = PanelCache::forServer($server);
            $count = 0;
            foreach ($byRoot as $root => $items) {
                foreach (array_chunk($items, 50) as $chunk) {
                    $wings->delete($root, array_column($chunk, 'id'));
                    foreach ($chunk as $r) {
                        match ($r['kind']) {
                            'car' => $cache->deleteCar($r['id']),
                            'track' => $cache->deleteTrack($r['id']),
                            'weather' => $cache->deleteWeather($r['id']),
                            default => null,
                        };
                        $count++;
                    }
                }
            }
            Catalog::forget($server);
            $this->acCatalog = null;
            Notification::make()->title($count === 1 ? 'Deleted ' . ($records[0]['name'] ?? '') : "Deleted $count items")->success()->send();
        } catch (\Throwable $e) {
            report($e);
            Notification::make()->title('Delete failed')->body('The game server node did not accept the request (' . class_basename($e) . ').')->danger()->send();
        }
        $this->resetTable();
    }

    /* ------------------------------------------------------------------ header actions */

    protected function getHeaderActions(): array
    {
        return LabeledActions::header([
            Action::make('rescan')
                ->label('Rescan')
                ->icon('tabler-refresh')
                ->color('gray')
                ->action(function () {
                    $this->catalog(true);
                    $this->resetTable();
                    Notification::make()->title('Content rescanned')->success()->send();
                }),
            ActionGroup::make([
                Action::make('toggleImages')
                    ->label(fn () => $this->showImages() ? 'Hide preview images' : 'Show preview images')
                    ->icon(fn () => $this->showImages() ? 'tabler-photo-off' : 'tabler-photo')
                    ->action(fn () => $this->toggleImages()),
                Action::make('toggleCache')
                    ->label(fn () => PanelCache::forServer($this->acServer())->isEnabled() ? 'Turn panel cache off' : 'Turn panel cache on')
                    ->icon('tabler-database')
                    ->visible(fn () => $this->canWrite())
                    ->requiresConfirmation()
                    ->modalHeading(fn () => PanelCache::forServer($this->acServer())->isEnabled() ? 'Turn panel cache off?' : 'Turn panel cache on?')
                    ->modalDescription(fn () => PanelCache::forServer($this->acServer())->isEnabled()
                        ? 'Cached names and preview images are deleted from the panel. Pages read from the game server again.'
                        : 'Car names, skins and preview images are stored on the panel so these pages load without asking the game server every time.')
                    ->action(function () {
                        $cache = PanelCache::forServer($this->acServer());
                        $on = ! $cache->isEnabled();
                        $cache->setEnabled($on);
                        if (! $on) {
                            $cache->clearAll();
                        }
                        Catalog::forget($this->acServer());
                        $this->catalog(true);
                        $this->resetTable();
                        Notification::make()->title($on ? 'Panel cache on' : 'Panel cache off')->success()->send();
                    }),
                Action::make('cacheSkins')
                    ->label('Cache all skin previews')
                    ->icon('tabler-download')
                    ->visible(fn () => PanelCache::forServer($this->acServer())->isEnabled())
                    ->action(function () {
                        $server = $this->acServer();
                        $cache = PanelCache::forServer($server);
                        try {
                            $paths = PanelCache::collectAllThumbnailPaths($this->catalog());
                            $saved = $cache->warmup(WingsClient::forServer($server), $paths);
                            Notification::make()->title($saved ? "Cached $saved new previews" : 'All previews were already cached')->success()->send();
                        } catch (\Throwable $e) {
                            report($e);
                            Notification::make()->title('Caching failed')->danger()->send();
                        }
                    }),
            ])->icon('tabler-dots-vertical')->color('gray')->label('More'),
        ]);
    }

    /* ------------------------------------------------------------------ upload jobs */

    /** Called by the uploader once an upload is on the panel and being unpacked. */
    public function trackJob(string $id, string $name): void
    {
        if (! preg_match('/^[a-f0-9]{16}$/', $id) || collect($this->jobs)->contains('id', $id)) {
            return;
        }
        array_unshift($this->jobs, ['id' => $id, 'name' => mb_substr($name, 0, 120), 'seen' => 'queued', 'created' => time()]);
    }

    /** Polled while a job is busy. Reacts once to each finished phase. */
    public function pollJobs(): void
    {
        $svc = ContentJobs::for($this->acServer());
        foreach ($this->jobs as $i => $job) {
            $status = $svc->status($job['id']);
            $phase = $status['phase'] ?? 'gone';
            if ($phase === $job['seen']) {
                continue;
            }
            $this->jobs[$i]['seen'] = $phase;
            if ($phase === 'ready') {
                $this->mountAction('review', ['job' => $job['id']]);
            } elseif ($phase === 'done') {
                $this->catalog(true);
                $this->resetTable();
                Notification::make()->title('Installed ' . $job['name'])->body($status['message'] ?? '')->success()->send();
            } elseif ($phase === 'error') {
                Notification::make()->title('Upload failed: ' . $job['name'])->body($status['message'] ?? '')->danger()->persistent()->send();
            }
        }
    }

    public function dismissJob(string $id): void
    {
        if (! $this->canWrite()) {
            return;
        }
        $svc = ContentJobs::for($this->acServer());
        $status = $svc->status($id);
        if ($status && $status['phase'] !== 'installing') {
            try {
                $svc->store()->delete($id);
            } catch (\Throwable) {
            }
        }
        $this->jobs = array_values(array_filter($this->jobs, fn ($j) => $j['id'] !== $id));
    }

    /** @return list<array{id:string,name:string,phase:string,message:string,progress:int,count:int}> */
    protected function jobRows(): array
    {
        $svc = ContentJobs::for($this->acServer());
        $rows = [];
        foreach ($this->jobs as $job) {
            $s = $svc->status($job['id']) ?? ['phase' => 'gone', 'message' => 'This upload was removed.', 'plan' => [], 'progress' => 0];
            $rows[] = [
                'id' => $job['id'],
                'name' => $job['name'],
                'phase' => $s['phase'],
                'message' => $s['message'],
                'progress' => (int) $s['progress'],
                'count' => count($s['plan']),
            ];
        }

        return $rows;
    }

    public function reviewAction(): Action
    {
        return Action::make('review')
            ->modalHeading(fn (array $arguments) => 'Review upload: ' . (collect($this->jobs)->firstWhere('id', $arguments['job'] ?? '')['name'] ?? ''))
            ->modalDescription(fn () => 'This is what was found in the upload. Untick anything you do not want, rename folders if needed, and choose what happens to items that are already installed.'
                . (\AcManager\Services\S3Content::fromConfig()->configured()
                    ? ' Cars, skins, tracks and weather are uploaded in full to the content bucket (players download them from there); the server only gets the files it needs to run.'
                    : ''))
            ->modalWidth(Width::FiveExtraLarge)
            ->modalSubmitActionLabel('Install')
            ->modalCancelActionLabel('Later')
            ->visible(fn () => $this->canWrite())
            ->fillForm(function (array $arguments): array {
                $status = ContentJobs::for($this->acServer())->status((string) ($arguments['job'] ?? ''));
                $items = [];
                foreach ($status['plan'] ?? [] as $p) {
                    $items[] = [
                        'id' => $p['id'],
                        'include' => $p['action'] !== 'skip',
                        'kind' => $p['kind'],
                        'name' => $p['name'],
                        'root' => $p['root'],
                        'exists' => (bool) $p['exists'],
                        'action' => $p['exists'] ? 'replace' : 'install',
                        'size' => ModInstaller::human((int) $p['sizeMb'] * 1048576),
                    ];
                }

                return ['items' => $items];
            })
            ->schema([
                Repeater::make('items')
                    ->hiddenLabel()
                    ->addable(false)
                    ->deletable(false)
                    ->reorderable(false)
                    ->table([
                        TableColumn::make('Install')->width('5rem'),
                        TableColumn::make('Type')->width('7rem'),
                        TableColumn::make('Folder name'),
                        TableColumn::make('Goes to'),
                        TableColumn::make('Size')->width('6rem'),
                        TableColumn::make('If already installed')->width('12rem'),
                    ])
                    ->schema([
                        Toggle::make('include')->hiddenLabel(),
                        Text::make(fn (Get $get) => match ($get('kind')) {
                            'car' => 'Car',
                            'track' => 'Track',
                            'skin' => 'Skin',
                            'weather' => 'Weather',
                            default => 'Other files',
                        })->badge()->color(fn (Get $get) => match ($get('kind')) {
                            'car' => 'primary',
                            'track' => 'success',
                            'skin' => 'info',
                            'weather' => 'warning',
                            default => 'gray',
                        }),
                        TextInput::make('name')
                            ->hiddenLabel()
                            ->disabled(fn (Get $get) => $get('kind') === 'other')
                            ->placeholder(fn (Get $get) => $get('kind') === 'other' ? 'Unpacked as-is' : 'folder_name')
                            ->regex('/^[A-Za-z0-9 _.\-]*$/')
                            ->required(fn (Get $get) => $get('include') && $get('kind') !== 'other'),
                        TextInput::make('root')
                            ->hiddenLabel()
                            ->disabled(fn (Get $get) => in_array($get('kind'), ['car', 'track', 'weather'], true))
                            ->placeholder(fn (Get $get) => $get('kind') === 'skin' ? 'content/cars/<car>/skins' : 'e.g. content/cars')
                            ->required(fn (Get $get) => (bool) $get('include')),
                        Text::make(fn (Get $get) => (string) $get('size'))->color('gray'),
                        Select::make('action')
                            ->hiddenLabel()
                            ->native(false)
                            ->selectablePlaceholder(false)
                            ->options(fn (Get $get) => $get('exists')
                                ? ['replace' => 'Replace it', 'merge' => 'Merge files into it', 'skip' => 'Keep existing, skip']
                                : ['install' => 'New, install'])
                            ->disabled(fn (Get $get) => ! $get('exists')),
                    ]),
            ])
            ->action(function (array $data, array $arguments) {
                // Rows are not reorderable, so row N is plan item N. Only editable fields come back in $data.
                $plan = ContentJobs::for($this->acServer())->status((string) ($arguments['job'] ?? ''))['plan'] ?? [];
                $choices = [];
                foreach (array_values($data['items'] ?? []) as $n => $item) {
                    if (! isset($plan[$n])) {
                        continue;
                    }
                    $choices[$plan[$n]['id']] = [
                        'include' => (bool) ($item['include'] ?? false),
                        'name' => (string) ($item['name'] ?? ''),
                        'root' => (string) ($item['root'] ?? ''),
                        'action' => (string) ($item['action'] ?? 'install'),
                    ];
                }
                try {
                    ContentJobs::for($this->acServer())->confirm((string) $arguments['job'], $choices);
                    foreach ($this->jobs as $i => $j) {
                        if ($j['id'] === $arguments['job']) {
                            $this->jobs[$i]['seen'] = 'installing';
                        }
                    }
                    Notification::make()->title('Installing…')->body('You can leave this page; the install keeps running.')->info()->send();
                } catch (\Throwable $e) {
                    Notification::make()->title('Could not start the install')->body($e->getMessage())->danger()->send();
                }
            });
    }
}
