{{-- Align and bold of a text element in the page designers. $path: "elements.N"; $justify: offer justify too. --}}
@props(['path', 'justify' => false])
<label style="font-size: .85rem;">{{ __('Align') }}
    <x-filament::input.wrapper>
        <x-filament::input.select wire:model.live="{{ $path }}.align">
            <option value="left">{{ __('Left') }}</option>
            <option value="center">{{ __('Center') }}</option>
            <option value="right">{{ __('Right') }}</option>
            @if ($justify)
                <option value="justify">{{ __('Justify') }}</option>
            @endif
        </x-filament::input.select>
    </x-filament::input.wrapper>
</label>
<label style="font-size: .85rem; display: flex; align-items: center; gap: .4rem; margin-top: 1.4rem;">
    <x-filament::input.checkbox wire:model.live="{{ $path }}.bold" />
    {{ __('Bold') }}
</label>
