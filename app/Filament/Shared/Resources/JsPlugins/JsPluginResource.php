<?php

namespace App\Filament\Shared\Resources\JsPlugins;

use App\Filament\Shared\Clusters\Settings;
use App\Filament\Shared\Resources\JsPlugins\Pages\ManageJsPlugins;
use App\Models\JsPlugin;
use BackedEnum;
use Closure;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * Settings → Plugins: JavaScript files run on every page (App\Models\JsPlugin), each turned on or off. For the super
 * administrator alone, and in no role's permissions.
 */
class JsPluginResource extends Resource
{
    protected static ?string $model = JsPlugin::class;

    protected static ?string $slug = 'plugins';

    protected static ?string $cluster = Settings::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPuzzlePiece;

    protected static ?int $navigationSort = 13;

    public static function getNavigationGroup(): ?string
    {
        return __('General');
    }

    public static function getModelLabel(): string
    {
        return __('Plugin');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Plugins');
    }

    public static function canAccess(): bool
    {
        return auth()->user()?->isSuperAdmin() ?? false;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            TextInput::make('name')
                ->label(__('Name'))
                ->required()
                ->maxLength(100),
            FileUpload::make('file')
                ->label(__('JavaScript file'))
                ->helperText(__('A .js file, up to 5 MB. Uploading another replaces it.'))
                ->required()
                ->disk(JsPlugin::DISK)
                ->directory(JsPlugin::DIRECTORY)
                ->visibility('private')
                ->storeFileNamesIn('file_name')
                ->preventFilePathTampering()
                ->maxSize(5120)
                // By its name and what is in it: the type a server reports for a script is often another's.
                ->rules([fn (): Closure => function (string $attribute, mixed $file, Closure $fail): void {
                    if ($file instanceof TemporaryUploadedFile && ! self::isJavaScript($file)) {
                        $fail(__('This is not a JavaScript (.js) file.'));
                    }
                }]),
            Toggle::make('is_enabled')
                ->label(__('Turned on'))
                ->helperText(__('Runs for everyone, from the next page each opens.'))
                ->default(true),
        ]);
    }

    /** Named .js, and text that is not a page or PHP. */
    private static function isJavaScript(TemporaryUploadedFile $file): bool
    {
        $code = (string) $file->get();

        return strtolower($file->getClientOriginalExtension()) === 'js'
            && trim($code) !== ''
            && mb_check_encoding($code, 'UTF-8')
            && ! str_contains($code, "\0")
            && preg_match('/^(\xEF\xBB\xBF)?\s*<(\?|!doctype|html|script)/i', $code) !== 1;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label(__('Name'))->weight('bold')->searchable()
                    ->description(fn (JsPlugin $record): ?string => $record->file_name),
                ToggleColumn::make('is_enabled')
                    ->label(__('Turned on'))
                    ->disabled(fn (): bool => ! self::canAccess())
                    ->afterStateUpdated(fn (bool $state) => Notification::make()->success()
                        ->title($state ? __('Turned on: it runs from the next page each user opens.') : __('Turned off: it stops at the next page each user opens.'))
                        ->send()),
                TextColumn::make('updated_at')->label(__('Last changed'))->dateTime(),
            ])
            ->defaultSort('id')
            ->recordActions([
                ActionGroup::make([
                    EditAction::make(),
                    DeleteAction::make(),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageJsPlugins::route('/'),
        ];
    }
}
