<x-filament-panels::page>
    {{-- Styles live inside the page component: a sibling root element breaks Livewire's DOM diffing. --}}
    <style>
        .acm-stats{display:grid;gap:1rem;grid-template-columns:repeat(auto-fit,minmax(13rem,1fr))}
        .acm-stat-label{font-size:.75rem;text-transform:uppercase;letter-spacing:.05em;opacity:.6;margin:0}
        .acm-stat-value{font-size:1.35rem;font-weight:700;line-height:1.25;margin:.2rem 0 0;overflow-wrap:anywhere}
        .acm-stat-sub{font-size:.8rem;opacity:.65;margin:.15rem 0 0}
        .acm-check{display:flex;gap:.75rem;align-items:flex-start;padding:.7rem 0;border-top:1px solid rgba(128,128,128,.15)}
        .acm-check:first-child{border-top:0;padding-top:0}
        .acm-check-icon{width:1.35rem;height:1.35rem;flex:none;margin-top:.1rem}
        .acm-check-body{flex:1;min-width:0}
        .acm-check-title{font-weight:600;font-size:.9rem;margin:0}
        .acm-check-detail{font-size:.8rem;opacity:.7;margin:.1rem 0 0}
        .acm-links{display:grid;gap:.75rem;grid-template-columns:repeat(auto-fill,minmax(14rem,1fr))}
        .acm-link{display:flex;gap:.75rem;align-items:flex-start;padding:.85rem 1rem;border:1px solid rgba(128,128,128,.2);border-radius:.75rem;transition:border-color .15s,background-color .15s}
        .acm-link:hover{border-color:var(--primary-500);background:color-mix(in oklab,var(--primary-500) 6%,transparent)}
        .acm-link-icon{width:1.4rem;height:1.4rem;flex:none;color:var(--primary-500)}
        .acm-link-title{font-weight:600;font-size:.9rem;margin:0}
        .acm-link-text{font-size:.8rem;opacity:.65;margin:.15rem 0 0}
        .acm-track{display:grid;gap:1rem;grid-template-columns:minmax(0,16rem) 1fr;align-items:center}
        .acm-track img{width:100%;border-radius:.6rem;aspect-ratio:16/9;object-fit:cover;background:rgba(128,128,128,.1)}
        .acm-chips{display:flex;flex-wrap:wrap;gap:.35rem;margin-top:.5rem}
        @media (max-width:640px){.acm-track{grid-template-columns:1fr}}
    </style>

    @if ($loadError)
        <x-filament::section icon="tabler-plug-connected-x" icon-color="danger" heading="Can't reach the game server">
            <p style="margin:0;font-size:.9rem">{{ $loadError }}</p>
            <x-slot name="footer">
                <x-filament::button icon="tabler-refresh" color="gray" onclick="window.location.reload()">Try again</x-filament::button>
            </x-slot>
        </x-filament::section>
    @else
        @php($s = $summary)
        @php($failing = collect($s['checks'] ?? [])->where('ok', false)->count())

        <div class="acm-stats">
            <x-filament::section compact>
                <p class="acm-stat-label">Track</p>
                <p class="acm-stat-value">{{ $s['track'] ?? 'None chosen' }}</p>
                <p class="acm-stat-sub">{{ $s['trackInstalled'] ? ($s['trackMeta'] ?: $s['trackId']) : ($s['trackId'] ? 'Not installed' : 'Pick one in Setup') }}</p>
            </x-filament::section>
            <x-filament::section compact>
                <p class="acm-stat-label">Grid</p>
                <p class="acm-stat-value">{{ $s['slots'] }} {{ \Illuminate\Support\Str::plural('slot', $s['slots']) }}</p>
                <p class="acm-stat-sub">{{ $s['players'] }} for players · {{ $s['ai'] }} AI{{ $s['spectators'] ? ' · ' . $s['spectators'] . ' spectators' : '' }}</p>
            </x-filament::section>
            <x-filament::section compact>
                <p class="acm-stat-label">Conditions</p>
                <p class="acm-stat-value">{{ $s['weather'] }}{{ $s['rain'] ? ', rain' : '' }}</p>
                <p class="acm-stat-sub">{{ $s['clock'] ? $s['clock'] . ' in game' : 'Default time' }}{{ $s['temp'] !== null ? ' · ' . $s['temp'] . ' °C' : '' }}</p>
            </x-filament::section>
            <x-filament::section compact>
                <p class="acm-stat-label">Installed content</p>
                <p class="acm-stat-value">{{ $s['cars'] }} cars · {{ $s['tracks'] }} tracks</p>
                <p class="acm-stat-sub">{{ $s['weatherCount'] }} weather profiles</p>
            </x-filament::section>
        </div>

        <x-filament::section
            :icon="$failing ? 'tabler-alert-triangle' : 'tabler-circle-check'"
            :icon-color="$failing ? 'warning' : 'success'"
            :heading="$failing ? 'Needs attention before the server can start' : 'Ready to start'"
            :description="$failing ? 'Fix the items marked below.' : 'Track, cars and grid look good.'">
            <div>
                @foreach ($s['checks'] ?? [] as $check)
                    <div class="acm-check">
                        <x-filament::icon :icon="$check['ok'] ? 'tabler-circle-check-filled' : 'tabler-alert-circle-filled'"
                            class="acm-check-icon" style="color: var({{ $check['ok'] ? '--success-500' : '--warning-500' }})" />
                        <div class="acm-check-body">
                            <p class="acm-check-title">{{ $check['label'] }}</p>
                            <p class="acm-check-detail">{{ $check['detail'] }}</p>
                        </div>
                        @unless ($check['ok'])
                            <x-filament::button size="sm" color="gray" tag="a" :href="$check['url']" icon="tabler-arrow-right" icon-position="after">{{ $check['fix'] }}</x-filament::button>
                        @endunless
                    </div>
                @endforeach
            </div>
        </x-filament::section>

        @if ($s['trackInstalled'] || count($s['gridCars']))
            <x-filament::section icon="tabler-flag-3" heading="Current setup">
                <div class="acm-track">
                    @if ($s['trackThumb'])
                        <img src="{{ $s['trackThumb'] }}" alt="" loading="lazy" onerror="this.style.visibility='hidden'">
                    @endif
                    <div>
                        <p class="acm-stat-value" style="margin:0">{{ $s['track'] ?? 'No track' }}</p>
                        <p class="acm-stat-sub">
                            {{ $s['freeroam'] ? 'Freeroam (endless practice)' : 'Timed sessions' }}
                            · {{ $s['aiEnabled'] ? 'AI traffic on' : 'AI traffic off' }}
                            · Max {{ $s['maxClients'] }} players
                            @if ($s['udpPort']) · UDP/TCP {{ $s['udpPort'] }}, HTTP {{ $s['httpPort'] }} @endif
                        </p>
                        @if (count($s['gridCars']))
                            <div class="acm-chips">
                                @foreach (array_slice($s['gridCars'], 0, 12) as $car)
                                    <x-filament::badge color="gray">{{ $car }}</x-filament::badge>
                                @endforeach
                                @if (count($s['gridCars']) > 12)
                                    <x-filament::badge color="gray">+{{ count($s['gridCars']) - 12 }} more</x-filament::badge>
                                @endif
                            </div>
                        @endif
                    </div>
                </div>
            </x-filament::section>
        @endif
    @endif

    <x-filament::section icon="tabler-adjustments" heading="Change settings">
        <div class="acm-links">
            @foreach ($this->sections() as $link)
                <a href="{{ $link['url'] }}" class="acm-link" wire:navigate>
                    <x-filament::icon :icon="$link['icon']" class="acm-link-icon" />
                    <span>
                        <p class="acm-link-title">{{ $link['title'] }}</p>
                        <p class="acm-link-text">{{ $link['text'] }}</p>
                    </span>
                </a>
            @endforeach
        </div>
    </x-filament::section>
</x-filament-panels::page>
