{{--
    A matter's procedures (ProcedureLinker::checklist()), by section in the order they happen: each done — on which
    dates, by Wakeel or by hand — or still to do. Filament's sections and classes the theme already has.
--}}
@php
    $sections = $rows->groupBy(fn (array $row): string => (string) $row['procedure']->section);
    $done = $rows->filter(fn (array $row): bool => $row['steps']->isNotEmpty())->count();
@endphp
<div class="flex flex-col gap-4">
    <p class="text-sm font-medium">
        {{ __(':done of :total procedures done', ['done' => $done, 'total' => $rows->count()]) }}
    </p>

    @foreach ($sections as $section => $items)
        <x-filament::section :heading="$section" compact>
            <ul class="flex flex-col gap-3">
                @foreach ($items as $row)
                    @php($steps = $row['steps'])
                    <li class="flex items-start gap-3" data-procedure="{{ $row['procedure']->getKey() }}" data-done="{{ $steps->isNotEmpty() ? '1' : '0' }}">
                        @if ($steps->isNotEmpty())
                            <x-filament::icon icon="heroicon-s-check-circle" class="h-5 w-5 shrink-0 text-success-600" />
                        @else
                            <x-filament::icon icon="heroicon-o-clock" class="h-5 w-5 shrink-0 text-gray-400" />
                        @endif
                        <div class="min-w-0">
                            <div class="text-sm font-medium">{{ $row['procedure']->name }}</div>
                            <div class="text-xs text-gray-500">
                                @forelse ($steps as $step)
                                    <span>{{ $step->happened_at?->format('d/m/Y') }} ({{ $step->isAutomatic() ? __('By Wakeel') : __('By hand') }})</span>@if (! $loop->last)، @endif
                                @empty
                                    {{ __('Not done yet') }}
                                @endforelse
                            </div>
                        </div>
                    </li>
                @endforeach
            </ul>
        </x-filament::section>
    @endforeach
</div>
