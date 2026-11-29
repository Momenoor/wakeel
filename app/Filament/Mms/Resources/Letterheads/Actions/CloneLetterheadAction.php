<?php

namespace App\Filament\Mms\Resources\Letterheads\Actions;

use App\Filament\Mms\Resources\Letterheads\LetterheadResource;
use App\Models\Letterhead;
use Filament\Actions\ReplicateAction;

/**
 * A copy of the letterhead to start another from — margins, watermark,
 * designed elements, and its images copied to files of its own — named
 * "<name> (copy)", not the default, and opened for editing.
 */
class CloneLetterheadAction
{
    public static function make(): ReplicateAction
    {
        return ReplicateAction::make('clone')
            ->label(__('Clone'))
            ->icon('heroicon-o-document-duplicate')
            ->color('gray')
            // The list counts its templates; not a column.
            ->excludeAttributes(['templates_count'])
            ->modalDescription(__('A copy is made and opened for editing.'))
            ->beforeReplicaSaved(fn (Letterhead $replica) => $replica->prepareAsCopy())
            ->successRedirectUrl(fn (Letterhead $replica): string => LetterheadResource::getUrl('edit', ['record' => $replica]));
    }
}
