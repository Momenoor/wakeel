{{-- The New Year greeting beside the user menu; a click stops the snow and lights in this browser, or starts them again. --}}
<button type="button" class="wk-ny-greeting" data-wk-new-year
    title="{{ __('Snow and lights: on or off') }}"
    aria-label="{{ __('Happy New Year :year', ['year' => \App\Support\NewYearTheme::YEAR]) }} — {{ __('Snow and lights: on or off') }}">
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" aria-hidden="true">
        <path d="M12 2v20M3.3 7l17.4 10M20.7 7 3.3 17M9.5 3.5 12 6l2.5-2.5M9.5 20.5 12 18l2.5 2.5M3 10.5l3.5-1-1-3.5M21 13.5l-3.5 1 1 3.5M3 13.5l3.5 1-1 3.5M21 10.5l-3.5-1 1-3.5" />
    </svg>
    <span>{{ __('Happy New Year :year', ['year' => \App\Support\NewYearTheme::YEAR]) }}</span>
</button>
