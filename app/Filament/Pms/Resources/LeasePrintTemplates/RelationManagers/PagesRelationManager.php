<?php

namespace App\Filament\Pms\Resources\LeasePrintTemplates\RelationManagers;

use App\Filament\Concerns\HasRelationManagerPermission;
use App\Livewire\Pms\PrintTemplatePageBuilder;
use App\Support\ScreenPermissions;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class PagesRelationManager extends RelationManager
{
    use HasRelationManagerPermission;

    public static function viewPermission(): string
    {
        return ScreenPermissions::PRINT_TEMPLATE_PAGES;
    }

    protected static string $relationship = 'pages';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Page Templates');
    }

    public static function getModelLabel(): string
    {
        return __('Page Template');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Page Templates');
    }

    public static function getNavigationLabel(): string
    {
        return __('Page Templates');
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('page_number')
                ->label(__('Page Number'))
                ->numeric()
                ->minValue(1)
                ->required(),
            FileUpload::make('background_image_path')
                ->label(__('Background Image'))
                ->disk('public')
                ->directory('lease-print-templates')
                ->image()
                ->visibility('public')
                ->required()
                ->columnSpanFull(),
        ])->columns(2);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('page_number')
            ->columns([
                TextColumn::make('page_number')
                    ->label(__('Page'))
                    ->sortable(),
                ImageColumn::make('background_image_path')
                    ->label(__('Preview'))
                    ->disk('public')
                    ->imageHeight(80),
                TextColumn::make('fields_count')
                    ->label(__('Fields Placed'))
                    ->counts('fields'),
            ])
            ->defaultSort('page_number')
            ->headerActions([
                CreateAction::make()
                    ->mutateDataUsing(fn (array $data): array => $this->withImageDimensions($data)),
            ])
            ->recordActions([
                ActionGroup::make([
                    Action::make('edit_field_positions')
                        ->label(__('Edit Field Positions'))
                        ->icon('heroicon-o-cursor-arrow-rays')
                        ->color('info')
                        ->visible(fn ($record): bool => filled($record->background_image_path))
                        ->modalHeading(__('Place Fields'))
                        ->modalWidth('7xl')
                        ->modalSubmitAction(false)
                        ->modalCancelActionLabel(__('Close'))
                        ->schema(fn ($record): array => [
                            Livewire::make(PrintTemplatePageBuilder::class, ['pageId' => $record->id])
                                ->key('print-template-page-builder-'.$record->id),
                        ]),
                    EditAction::make()
                        ->mutateDataUsing(fn (array $data): array => $this->withImageDimensions($data)),
                    DeleteAction::make(),
                ]),
            ])
            ->emptyStateHeading(__('No pages yet'));
    }

    /**
     * Captures the uploaded image's natural pixel dimensions once, at
     * upload time, rather than re-reading the file on every print.
     */
    private function withImageDimensions(array $data): array
    {
        if (blank($data['background_image_path'] ?? null)) {
            return $data;
        }

        $dimensions = @getimagesize(Storage::disk('public')->path($data['background_image_path']));

        if ($dimensions !== false) {
            $data['image_width'] = $dimensions[0];
            $data['image_height'] = $dimensions[1];
        }

        return $data;
    }
}
