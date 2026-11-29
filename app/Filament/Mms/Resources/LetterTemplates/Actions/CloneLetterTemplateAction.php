<?php

namespace App\Filament\Mms\Resources\LetterTemplates\Actions;

use App\Filament\Mms\Resources\LetterTemplates\LetterTemplateResource;
use App\Models\LetterTemplate;
use Filament\Actions\ReplicateAction;

/**
 * A copy of the template to start another from — its wording, fields,
 * letterhead, fonts, for matters (committee / individual), matter types,
 * courts and entities — named "<name> (copy)", with a slug of its own,
 * not the default, and opened for editing.
 */
class CloneLetterTemplateAction
{
    public static function make(): ReplicateAction
    {
        return ReplicateAction::make('clone')
            ->label(__('Clone'))
            ->icon('heroicon-o-document-duplicate')
            ->color('gray')
            ->modalDescription(__('A copy is made and opened for editing.'))
            ->beforeReplicaSaved(fn (LetterTemplate $replica) => $replica->prepareAsCopy())
            ->afterReplicaSaved(fn (LetterTemplate $replica, LetterTemplate $record) => $replica->copyLinksFrom($record))
            ->successRedirectUrl(fn (LetterTemplate $replica): string => LetterTemplateResource::getUrl('edit', ['record' => $replica]));
    }
}
