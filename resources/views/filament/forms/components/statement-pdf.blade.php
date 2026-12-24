{{-- App\Filament\Forms\Components\StatementPdf: a PDF's words, read in the browser (resources/js/statement-pdf-field.js). --}}
<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    <div
        wire:ignore
        x-load
        x-load-src="{{ \Illuminate\Support\Facades\Vite::asset('resources/js/statement-pdf-field.js') }}"
        x-data="statementPdfField({
            state: $wire.$entangle(@js($getStatePath())),
            messages: @js([
                'read' => __(':pages pages read, :rows lines of text.'),
                'picture' => __('This PDF has no text to read: it is a picture. Bring in the Excel file, or add its lines one by one.'),
                'password' => __('This PDF is locked: enter its password.'),
                'wrong' => __('This is not its password.'),
                'failed' => __('This PDF could not be read.'),
            ]),
        })"
        class="flex flex-col gap-2 text-sm"
    >
        <input
            type="file"
            accept="application/pdf,.pdf"
            x-ref="file"
            x-on:change="choose()"
            aria-label="{{ $getLabel() }}"
            class="block w-full rounded-lg border border-gray-300 bg-white p-2 text-gray-700 dark:border-white/20 dark:bg-white/5 dark:text-gray-200"
        >
        <div x-show="locked" x-cloak class="flex gap-2">
            <x-filament::input.wrapper class="flex-1">
                <x-filament::input type="password" x-model="password" autocomplete="off" x-on:keydown.enter.prevent="read()" :placeholder="__('Password of the PDF')" />
            </x-filament::input.wrapper>
            <x-filament::button color="gray" x-on:click="read()">{{ __('Open') }}</x-filament::button>
        </div>
        <p x-show="message" x-cloak x-text="message" x-bind:class="failed ? 'text-danger-600 dark:text-danger-400' : 'text-gray-600 dark:text-gray-400'" role="status"></p>
    </div>
</x-dynamic-component>
