<?php

namespace App\Filament\Mms\Actions\Request;

use App\Models\MatterRequest;
use App\Services\MMS\Requests\RequestWhatsApp;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;

/**
 * The request's WhatsApp message sent again — to the reviewers (the report, with its buttons) and the admins
 * chosen, all of them unless some are unticked. Each message is logged on the request (WhatsApp messages).
 */
class ResendRequestWhatsAppAction extends Action
{
    public static function getDefaultName(): ?string
    {
        return 'resend_request_whatsapp';
    }

    public function setUp(): void
    {
        parent::setUp();
        $this
            ->label(__('Resend WhatsApp message'))
            ->icon('heroicon-o-arrow-path')
            ->color('success')
            ->visible(fn (MatterRequest $record): bool => RequestWhatsApp::canResend($record, auth()->user()))
            ->modalHeading(__('Resend the request on WhatsApp'))
            ->modalSubmitActionLabel(__('Send'))
            ->action(function (MatterRequest $record, array $data): void {
                if (RequestWhatsApp::recipients($record)->isEmpty()) {
                    Notification::make()->warning()->title(__('Nobody to send it to on WhatsApp.'))->send();

                    return;
                }

                $result = app(RequestWhatsApp::class)->resend($record, (array) ($data['recipients'] ?? []));

                Notification::make()
                    ->title($result['failed'] === 0 ? __('Sent on WhatsApp.') : __('Some messages were not sent.'))
                    ->body(__('Sent: :sent — not sent: :failed. See WhatsApp messages below.', $result))
                    ->status($result['failed'] === 0 ? 'success' : ($result['sent'] === 0 ? 'danger' : 'warning'))
                    ->send();
            });
    }

    public function getSchema(Schema $schema): Schema
    {
        return $schema->components([
            CheckboxList::make('recipients')
                ->label(__('Send to'))
                ->options(fn (MatterRequest $record): array => RequestWhatsApp::recipients($record)
                    ->map(fn (array $recipient): string => ($recipient['user']->display_name ?: $recipient['user']->name)
                        .' — '.($recipient['role'] === RequestWhatsApp::REVIEWER ? __('Reviewer') : __('Admin')))
                    ->all())
                ->default(fn (MatterRequest $record): array => RequestWhatsApp::recipients($record)->keys()->all())
                ->bulkToggleable()
                ->required()
                ->helperText(fn (MatterRequest $record): ?string => RequestWhatsApp::recipients($record)->isEmpty()
                    ? __('Nobody to send it to on WhatsApp.')
                    : null),
        ]);
    }
}
