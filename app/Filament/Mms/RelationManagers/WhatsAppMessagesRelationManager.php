<?php

namespace App\Filament\Mms\RelationManagers;

use App\Enums\WhatsAppMessageStatus;
use App\Filament\Concerns\HasRelationManagerPermission;
use App\Models\Matter;
use App\Models\WhatsAppMessage;
use App\Support\Dates;
use App\Support\ScreenPermissions;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The WhatsApp messages sent about a request — on the request's page, and for all its requests in the matter's
 * WhatsApp tab: to whom, why, by whom (none: sent on its own), and what became of each — sent, delivered, read,
 * or failed and why — as Meta's webhook says.
 */
class WhatsAppMessagesRelationManager extends RelationManager
{
    use HasRelationManagerPermission;

    protected static string $relationship = 'whatsappMessages';

    public static function viewPermission(): string
    {
        return ScreenPermissions::MATTER_WHATSAPP_TAB;
    }

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('WhatsApp messages');
    }

    public static function getModelLabel(): string
    {
        return __('WhatsApp message');
    }

    public static function getPluralModelLabel(): string
    {
        return __('WhatsApp messages');
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['user', 'sender']))
            ->defaultSort('id', 'desc')
            ->emptyStateHeading(__('No WhatsApp messages yet'))
            ->columns([
                TextColumn::make('created_at')
                    ->label(__('Date'))
                    ->date()
                    ->description(fn (WhatsAppMessage $record): ?string => $record->created_at ? Dates::time($record->created_at) : null)
                    ->extraCellAttributes(['style' => 'white-space: nowrap']),
                TextColumn::make('user.name')
                    ->label(__('Recipient'))
                    ->state(fn (WhatsAppMessage $record): string => (string) ($record->user?->display_name ?: $record->user?->name ?: $record->phone))
                    ->description(fn (WhatsAppMessage $record): ?string => $record->phone)
                    ->wrap(),
                TextColumn::make('matter_request_id')
                    ->label(__('Request'))
                    ->formatStateUsing(fn ($state): string => '#'.$state)
                    ->url(fn (WhatsAppMessage $record): ?string => $record->matter_request_id ? route('filament.mms.resources.matter-requests.view', $record->matter_request_id) : null)
                    ->color('primary')
                    // On the request's own page, it is that one.
                    ->visible(fn (): bool => $this->getOwnerRecord() instanceof Matter),
                TextColumn::make('purpose')
                    ->label(__('Message'))
                    ->badge()
                    ->color('gray')
                    ->formatStateUsing(fn (?string $state): string => WhatsAppMessage::purposeLabel($state))
                    ->toggledHiddenOnPhone(),
                TextColumn::make('status')
                    ->label(__('Status'))
                    ->badge()
                    ->tooltip(fn (WhatsAppMessage $record): ?string => $record->error),
                TextColumn::make('delivered_at')
                    ->label(__('Delivered'))
                    ->dateTime()
                    ->placeholder('—')
                    ->toggledHiddenOnPhone(),
                TextColumn::make('read_at')
                    ->label(__('Read'))
                    ->dateTime()
                    ->placeholder('—')
                    ->toggledHiddenOnPhone(),
                TextColumn::make('sender.name')
                    ->label(__('Sender'))
                    ->state(fn (WhatsAppMessage $record): ?string => $record->sender?->display_name ?: $record->sender?->name)
                    ->placeholder(__('The system'))
                    ->toggledHiddenOnPhone(),
                TextColumn::make('error')
                    ->label(__('Why it failed'))
                    ->wrap()
                    ->limit(200)
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('Status'))
                    ->options(WhatsAppMessageStatus::class),
            ]);
    }
}
