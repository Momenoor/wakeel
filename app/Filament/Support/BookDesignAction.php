<?php

namespace App\Filament\Support;

use App\Enums\LetterTemplateCategories;
use App\Filament\Mms\Resources\LetterTemplates\LetterTemplateResource;
use App\Models\LetterTemplate;
use Filament\Actions\Action;
use Illuminate\Database\Eloquent\Builder;

/** From the invoices or the receipts to the design they are printed in, to edit it. */
class BookDesignAction
{
    public static function make(LetterTemplateCategories ...$categories): Action
    {
        $designs = fn (): Builder => LetterTemplate::query()->whereIn('category', array_column($categories, 'value'));

        return Action::make('edit_design')
            ->label(__('Edit the design'))
            ->icon('heroicon-o-paint-brush')
            ->color('gray')
            ->visible(fn (): bool => LetterTemplateResource::canAccess() && (auth()->user()?->can('Update:LetterTemplate') ?? false))
            // The only one is opened; of several, their list.
            ->url(fn (): string => $designs()->count() === 1
                ? LetterTemplateResource::getUrl('edit', ['record' => $designs()->sole()])
                : LetterTemplateResource::getUrl('index', ['filters' => ['category' => ['values' => array_column($categories, 'value')]]]));
    }
}
