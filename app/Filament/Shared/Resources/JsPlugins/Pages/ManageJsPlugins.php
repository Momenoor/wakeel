<?php

namespace App\Filament\Shared\Resources\JsPlugins\Pages;

use App\Filament\Shared\Resources\JsPlugins\JsPluginResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageJsPlugins extends ManageRecords
{
    protected static string $resource = JsPluginResource::class;

    public function getSubheading(): ?string
    {
        return __('JavaScript files that run on every page, for everyone signed in. A plugin can do whatever the user looking at the page can: add only files you trust. None runs on this page, so one that breaks the others can be turned off here.');
    }

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label(__('Upload plugin'))];
    }
}
