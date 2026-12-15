<?php

namespace AcManager\Filament\Server\Pages;

use AcManager\Filament\Server\Pages\Concerns\InteractsWithAcServer;
use AcManager\Services\CmLinks;
use AcManager\Services\S3Content;
use AcManager\Services\WingsClient;
use AcManager\Support\LabeledActions;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

/** Download links: Content Manager links for missing cars, skins, track and weather, built from the content bucket. */
class AcLinksPage extends Page
{
    use InteractsWithAcServer;

    protected string $view = 'assetto-corsa-manager::links';

    protected static ?string $slug = 'ac-links';

    protected static ?int $navigationSort = 42;

    protected static string|\BackedEnum|null $navigationIcon = 'tabler-cloud-download';

    public static function getNavigationLabel(): string
    {
        return 'Download links';
    }

    public function getTitle(): string
    {
        return 'Download links';
    }

    public function getSubheading(): ?string
    {
        return 'Players missing a car, skin, track or weather get a download button in Content Manager.';
    }

    protected function links(): CmLinks
    {
        return CmLinks::for($this->acServer());
    }

    /** Everything the view needs. */
    public function viewState(): array
    {
        $links = $this->links();
        $state = $links->state();
        $items = (array) ($state['items'] ?? []);

        return [
            'configured' => S3Content::fromConfig()->configured(),
            'enabled' => $links->isEnabled(),
            'running' => $links->isRunning() || (($state['queuedAt'] ?? 0) > ($state['startedAt'] ?? 0) && ($state['queuedAt'] ?? 0) > time() - 120),
            'phase' => (string) ($state['phase'] ?? ''),
            'message' => (string) ($state['message'] ?? ''),
            'finishedAt' => (int) ($state['finishedAt'] ?? 0),
            'restartNeeded' => ! empty($state['restartNeeded']),
            'items' => $items,
            'counts' => array_count_values(array_column($items, 'status')),
            'isAdmin' => (bool) auth()->user()?->isRootAdmin(),
        ];
    }

    protected function getHeaderActions(): array
    {
        return LabeledActions::header([
            Action::make('scan')
                ->label('Scan & link now')
                ->icon('tabler-refresh')
                ->visible(fn () => $this->canWrite() && $this->links()->isEnabled() && S3Content::fromConfig()->configured())
                ->action(function () {
                    CmLinks::queue($this->acServer());
                    Notification::make()->title('Scanning the bucket')->body('The links are updated in a few seconds.')->success()->send();
                }),
            Action::make('restart')
                ->label('Restart server')
                ->icon('tabler-reload')
                ->color('warning')
                ->visible(fn () => $this->canRestart() && ! empty($this->links()->state()['restartNeeded']))
                ->requiresConfirmation()
                ->modalDescription('The server reads the download links when it starts. Players are disconnected while it restarts.')
                ->action(function () {
                    try {
                        WingsClient::forServer($this->acServer())->power('restart');
                        $this->links()->patchState(['restartNeeded' => false]);
                        Notification::make()->title('Restarting the server')->success()->send();
                    } catch (\Throwable $e) {
                        report($e);
                        Notification::make()->title('Restart failed')->body('The game server node did not answer.')->danger()->send();
                    }
                }),
            ActionGroup::make([
                Action::make('toggle')
                    ->label(fn () => $this->links()->isEnabled() ? 'Turn download links off' : 'Turn download links on')
                    ->icon(fn () => $this->links()->isEnabled() ? 'tabler-link-off' : 'tabler-link')
                    ->visible(fn () => $this->canWrite() && S3Content::fromConfig()->configured())
                    ->requiresConfirmation()
                    ->modalDescription(fn () => $this->links()->isEnabled()
                        ? 'Links stop updating. The current cfg/cm_content/content.json stays on the server until you delete it.'
                        : 'The plugin looks up what this server uses in the bucket and writes cfg/cm_content/content.json. It updates by itself when you change the track, cars or weather.')
                    ->action(fn () => $this->toggle()),
                Action::make('allLan')
                    ->label('Switch all to LAN links')
                    ->icon('tabler-home-link')
                    ->visible(fn () => $this->canWrite() && $this->links()->isEnabled() && CmLinks::lanPanelUrl() !== '')
                    ->requiresConfirmation()
                    ->modalDescription('Everything in the list below gets a link that only works for players on your own network. Restart the server afterwards.')
                    ->action(fn () => $this->switchAll(true)),
                Action::make('allPublic')
                    ->label('Switch all to public links')
                    ->icon('tabler-world')
                    ->visible(fn () => $this->canWrite() && $this->links()->isEnabled() && CmLinks::lanPanelUrl() !== '')
                    ->action(fn () => $this->switchAll(false)),
                Action::make('rotate')
                    ->label('New panel download address')
                    ->icon('tabler-key')
                    ->visible(fn () => $this->canWrite() && $this->links()->isEnabled())
                    ->requiresConfirmation()
                    ->modalDescription('Old download links stop working. The new ones are written to the server; restart it afterwards.')
                    ->action(function () {
                        $this->links()->token(rotate: true);
                        CmLinks::queue($this->acServer());
                        Notification::make()->title('New download address made')->success()->send();
                    }),
            ])->icon('tabler-dots-vertical')->color('gray')->label('More'),
        ]);
    }

    /** Switches every item in the list between the LAN and the public download address. */
    protected function switchAll(bool $lan): void
    {
        abort_unless($this->canWrite(), 403);
        $links = $this->links();
        $folder = ['car' => 'cars', 'track' => 'tracks', 'weather' => 'weather'];   // skins follow their car
        $keys = [];
        foreach ((array) ($links->state()['items'] ?? []) as $item) {
            if (isset($folder[$item['kind']])) {
                $keys[] = CmLinks::itemKey($folder[$item['kind']], (string) $item['id']);
            }
        }
        $links->setLan($keys, $lan);
        CmLinks::queue($this->acServer());
        Notification::make()->title($lan ? 'Switching to LAN links' : 'Switching to public links')->body('The links are updated in a few seconds.')->success()->send();
    }

    protected function toggle(): void
    {
        abort_unless($this->canWrite(), 403);
        $links = $this->links();
        $on = ! $links->isEnabled();
        $links->setEnabled($on);
        if ($on) {
            CmLinks::queue($this->acServer());
        }
        Notification::make()->title($on ? 'Download links on, scanning the bucket' : 'Download links off')->success()->send();
    }

    /** Polled by the view while a scan runs. */
    public function poll(): void {}
}
