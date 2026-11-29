<?php

namespace App\Filament\Mms\Resources\LetterTemplates\Pages;

use App\Filament\Mms\Resources\LetterTemplates\Actions\CloneLetterTemplateAction;
use App\Filament\Mms\Resources\LetterTemplates\Actions\PreviewLetterTemplateAction;
use App\Filament\Mms\Resources\LetterTemplates\LetterTemplateResource;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

class EditLetterTemplate extends EditRecord
{
    protected static string $resource = LetterTemplateResource::class;

    protected function getHeaderActions(): array
    {
        return [
            PreviewLetterTemplateAction::make(),
            ViewAction::make(),
            CloneLetterTemplateAction::make(),
            DeleteAction::make(),
        ];
    }
}
