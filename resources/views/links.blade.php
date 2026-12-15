<x-filament-panels::page>
    @php
        $v = $this->viewState();
        $status = fn ($s) => match ($s) {
            'linked' => ['Linked', 'success', 'tabler-link'],
            'archive', 'prebuilt' => ['Linked (bucket archive)', 'success', 'tabler-file-zip'],
            'missing' => ['Not in bucket', 'danger', 'tabler-alert-triangle'],
            'error' => ['Failed', 'danger', 'tabler-x'],
            default => [$s, 'gray', null],
        };
        $kind = ['car' => 'Car', 'skin' => 'Skin', 'track' => 'Track', 'weather' => 'Weather'];
        $human = fn (int $b) => $b >= 1073741824 ? round($b / 1073741824, 1) . ' GB' : ($b >= 1048576 ? round($b / 1048576, 1) . ' MB' : ($b > 0 ? max(1, round($b / 1024)) . ' KB' : ''));
    @endphp

    <div @if ($v['running']) wire:poll.3s="poll" @endif style="display:grid;gap:1.5rem">
        @if (! $v['configured'])
            <x-filament::section icon="tabler-database-off" icon-color="warning" heading="Content storage is not set up">
                <p style="margin:0;font-size:.9rem">
                    @if ($v['isAdmin'])
                        Open <strong>Admin › Plugins</strong>, then the settings of “Assetto Corsa Mods &amp; Server Settings”, and enter your storage endpoint, bucket and key. Everything else is found automatically.
                    @else
                        Ask a panel admin to connect the content bucket in the plugin settings.
                    @endif
                </p>
            </x-filament::section>
        @elseif (! $v['enabled'])
            <x-filament::section icon="tabler-link-off" heading="Download links are off for this server">
                <p style="margin:0;font-size:.9rem">Turn them on under <strong>More</strong>. The plugin then links the cars, skins, track and weather this server uses straight from the bucket (players get them as a zip, nothing is stored), and keeps the links up to date when you change them.</p>
            </x-filament::section>
        @else
            @if ($v['restartNeeded'])
                <x-filament::section icon="tabler-reload" icon-color="warning" heading="Restart the server to publish the new links" compact>
                    <p style="margin:0;font-size:.85rem;opacity:.8">The server reads its download links when it starts.</p>
                </x-filament::section>
            @endif

            <x-filament::section compact>
                <div style="display:flex;gap:1rem;align-items:center;flex-wrap:wrap">
                    @if ($v['running'])
                        <x-filament::loading-indicator style="width:1.25rem;height:1.25rem" />
                        <span style="font-size:.9rem">{{ $v['message'] ?: 'Starting' }}…</span>
                    @elseif ($v['phase'] === 'error')
                        <x-filament::badge color="danger" icon="tabler-alert-triangle">Scan failed</x-filament::badge>
                        <span style="font-size:.85rem">{{ $v['message'] }}</span>
                    @elseif ($v['finishedAt'])
                        <x-filament::badge color="success" icon="tabler-circle-check">{{ ($v['counts']['linked'] ?? 0) + ($v['counts']['archive'] ?? 0) + ($v['counts']['prebuilt'] ?? 0) }} linked</x-filament::badge>
                        @if ($v['counts']['missing'] ?? 0)
                            <x-filament::badge color="danger" icon="tabler-alert-triangle">{{ $v['counts']['missing'] }} not in bucket</x-filament::badge>
                        @endif
                        @if ($v['counts']['error'] ?? 0)
                            <x-filament::badge color="danger">{{ $v['counts']['error'] }} failed</x-filament::badge>
                        @endif
                        <span style="font-size:.8rem;opacity:.65">Last scan {{ \Illuminate\Support\Carbon::createFromTimestamp($v['finishedAt'])->diffForHumans() }}</span>
                        @if ($v['message'] !== '')
                            <span style="font-size:.8rem;color:var(--warning-600);white-space:pre-line">{{ $v['message'] }}</span>
                        @endif
                    @else
                        <span style="font-size:.9rem;opacity:.7">No scan yet.</span>
                    @endif
                </div>
            </x-filament::section>

            @if (count($v['items']))
                <x-filament::section heading="What this server uses" compact>
                    <div style="overflow-x:auto">
                        <table style="width:100%;font-size:.85rem;border-collapse:collapse">
                            <thead>
                                <tr style="text-align:left;opacity:.6;font-size:.75rem;text-transform:uppercase;letter-spacing:.04em">
                                    <th style="padding:.4rem .5rem">Type</th>
                                    <th style="padding:.4rem .5rem">Name</th>
                                    <th style="padding:.4rem .5rem">Status</th>
                                    <th style="padding:.4rem .5rem;text-align:right">Size</th>
                                    <th style="padding:.4rem .5rem"></th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($v['items'] as $i => $row)
                                    @php([$text, $color, $icon] = $status($row['status'] ?? ''))
                                    <tr wire:key="acm-link-{{ $i }}" style="border-top:1px solid rgba(128,128,128,.15)">
                                        <td style="padding:.45rem .5rem;opacity:.7">{{ $kind[$row['kind']] ?? $row['kind'] }}</td>
                                        <td style="padding:.45rem .5rem;font-weight:500;overflow-wrap:anywhere">{{ $row['id'] }}</td>
                                        <td style="padding:.45rem .5rem">
                                            <div style="display:flex;gap:.35rem;flex-wrap:wrap">
                                                <x-filament::badge :color="$color" :icon="$icon">{{ $text }}</x-filament::badge>
                                                @if (! empty($row['lan']))
                                                    <x-filament::badge color="warning" icon="tabler-home-link" tooltip="Only players on your own network can download this">LAN link</x-filament::badge>
                                                @endif
                                            </div>
                                            @if (($row['status'] ?? '') === 'error' && ! empty($row['message']))
                                                <div style="font-size:.75rem;color:var(--danger-600);margin-top:.2rem">{{ $row['message'] }}</div>
                                            @endif
                                        </td>
                                        <td style="padding:.45rem .5rem;text-align:right;opacity:.7;white-space:nowrap">{{ $human((int) ($row['size'] ?? 0)) }}</td>
                                        <td style="padding:.45rem .5rem;text-align:right">
                                            @if (! empty($row['url']))
                                                <x-filament::link :href="$row['url']" target="_blank" rel="noopener noreferrer" icon="tabler-download" size="sm">Download</x-filament::link>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </x-filament::section>
            @endif

            <p style="margin:0;font-size:.8rem;opacity:.65">
                Content Manager downloads missing cars, skins and the track by itself. AssettoServer does not pass weather on to Content Manager, so weather links appear in the server description in Content Manager instead.
                “Not in bucket” means the server uses it but the bucket does not have it: upload it to the bucket's
                <code>cars/</code>, <code>tracks/</code> or <code>weather/</code> folder and scan again.
            </p>
        @endif
    </div>
</x-filament-panels::page>
