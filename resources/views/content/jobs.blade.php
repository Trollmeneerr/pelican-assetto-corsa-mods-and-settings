@php
    $busy = collect($jobRows)->contains(fn ($j) => in_array($j['phase'], ['queued', 'extracting', 'installing'], true));
    $label = fn ($j) => match ($j['phase']) {
        'queued', 'extracting' => ['Unpacking', 'gray', 'tabler-loader-2'],
        'ready' => ['Waiting for review', 'warning', 'tabler-list-check'],
        'installing' => ['Installing', 'info', 'tabler-loader-2'],
        'done' => ['Installed', 'success', 'tabler-circle-check'],
        'error' => ['Failed', 'danger', 'tabler-alert-triangle'],
        default => ['Removed', 'gray', 'tabler-circle-x'],
    };
@endphp

<div @if ($busy) wire:poll.2s="pollJobs" @endif>
    @if (count($jobRows))
        <x-filament::section icon="tabler-list-details" heading="Uploads" compact>
            <div style="display:grid;gap:.5rem">
                @foreach ($jobRows as $job)
                    @php([$text, $color, $icon] = $label($job))
                    <div wire:key="acm-job-{{ $job['id'] }}"
                         style="display:grid;gap:.4rem;padding:.6rem .8rem;border:1px solid rgba(128,128,128,.2);border-radius:.6rem">
                        <div style="display:flex;align-items:center;gap:.6rem;flex-wrap:wrap">
                            <strong style="font-size:.875rem;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;flex:1">{{ $job['name'] }}</strong>
                            <x-filament::badge :color="$color" :icon="$icon">{{ $text }}</x-filament::badge>

                            @if ($job['phase'] === 'ready')
                                <x-filament::button size="xs" icon="tabler-list-check"
                                    wire:click="mountAction('review', { job: '{{ $job['id'] }}' })">
                                    Review {{ $job['count'] }} {{ \Illuminate\Support\Str::plural('item', $job['count']) }}
                                </x-filament::button>
                            @endif
                            @if ($job['phase'] !== 'installing')
                                <x-filament::icon-button icon="tabler-x" color="gray" size="sm" label="Dismiss"
                                    wire:click="dismissJob('{{ $job['id'] }}')" />
                            @endif
                        </div>

                        @if ($job['phase'] === 'installing')
                            <div style="height:.375rem;border-radius:999px;background:rgba(128,128,128,.2);overflow:hidden">
                                <i style="display:block;height:100%;width:{{ max(3, $job['progress']) }}%;background:var(--primary-500);transition:width .3s"></i>
                            </div>
                        @endif
                        @if ($job['message'] !== '' && $job['phase'] !== 'ready')
                            <span style="font-size:.8rem;{{ $job['phase'] === 'error' ? 'color:var(--danger-600)' : 'opacity:.7' }}">{{ $job['message'] }}</span>
                        @endif
                    </div>
                @endforeach
            </div>
        </x-filament::section>
    @endif
</div>
