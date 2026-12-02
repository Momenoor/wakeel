<?php

namespace App\Services;

use App\Enums\WhatsAppMessageStatus;
use App\Models\MatterRequest;
use App\Models\User;
use App\Models\WhatsAppMessage;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class WhatsAppService
{
    /** The approved Meta template a new request is announced on. */
    public const NEW_REQUEST_TEMPLATE = 'new_request_notification';

    /**
     * إرسال إشعار بطلب جديد — logged (WhatsAppMessage) with what became of it: sent, or why not. One that
     * cannot go is logged and never stops the others.
     */
    public static function notifyNewRequest(User $user, MatterRequest $matterRequest): WhatsAppMessage
    {
        // تصحيح: استخدام self:: بدلاً من $this لأن الدالة static
        $formattedPhone = self::formatWhatsAppNumber($user->phone ?? $user->party?->phone);
        $log = [
            'matter_id' => $matterRequest->matter_id,
            'matter_request_id' => $matterRequest->getKey(),
            'user_id' => $user->getKey(),
            'phone' => $formattedPhone,
            'purpose' => WhatsAppMessage::NEW_REQUEST,
            'template' => self::NEW_REQUEST_TEMPLATE,
        ];

        if (is_null($formattedPhone)) {
            Log::error('Failed to format WhatsApp number for user: '.$user->id);

            return WhatsAppMessage::track($log, fn (): string => throw new RuntimeException(__('No valid WhatsApp number.')), rethrow: false);
        }

        $message = WhatsAppMessage::track($log, function () use ($formattedPhone, $user, $matterRequest): string {
            $response = Http::withToken(config('services.whatsapp.token'))
                ->post('https://graph.facebook.com/v19.0/'.config('services.whatsapp.phone_id').'/messages', [
                    'messaging_product' => 'whatsapp',
                    'to' => $formattedPhone, // استخدام الرقم المنسق والمحقق
                    'type' => 'template',
                    'template' => [
                        'name' => self::NEW_REQUEST_TEMPLATE,
                        'language' => ['code' => 'ar_AE'],
                        'components' => [
                            [
                                'type' => 'body',
                                'parameters' => [
                                    ['type' => 'text', 'parameter_name' => 'name', 'text' => (string) $user->display_name],
                                    ['type' => 'text', 'parameter_name' => 'request_number', 'text' => (string) $matterRequest->id],
                                    ['type' => 'text', 'parameter_name' => 'request_by', 'text' => (string) ($matterRequest->requestBy?->display_name ?: __('The system'))],
                                    ['type' => 'text', 'parameter_name' => 'matter_number', 'text' => (string) $matterRequest->matter->number.'/'.$matterRequest->matter->year.'-'.(string) $matterRequest->matter->type->name],
                                    ['type' => 'text', 'parameter_name' => 'request_type', 'text' => (string) $matterRequest->type->getLabel()],
                                    ['type' => 'text', 'parameter_name' => 'request_date', 'text' => (string) $matterRequest->created_at->format('Y-m-d')],
                                    ['type' => 'text', 'parameter_name' => 'request_status', 'text' => (string) $matterRequest->status->getLabel()],
                                ],
                            ],
                            [
                                'type' => 'button',
                                'sub_type' => 'url',
                                'index' => 0,
                                'parameters' => [
                                    ['type' => 'text', 'parameter_name' => 'request_number', 'text' => (string) $matterRequest->id],
                                ],
                            ],
                        ],
                    ],
                ]);

            if ($response->failed()) {
                // سيعطيك هذا تفاصيل أكثر في ملف storage/logs/laravel.log
                Log::error('WhatsApp Error:', (array) $response->json());

                throw new RuntimeException('WhatsApp '.$response->status().': '.($response->json('error.message') ?: $response->body()));
            }

            return (string) $response->json('messages.0.id');
        }, rethrow: false);

        if ($message->status === WhatsAppMessageStatus::FAILED) {
            Log::warning('New request not sent on WhatsApp: '.$message->error, ['user' => $user->getKey(), 'request' => $matterRequest->getKey()]);
        }

        return $message;
    }

    public static function formatWhatsAppNumber($number): ?string
    {
        if (is_array($number)) {
            $number = $number[0] ?? null;
        }

        if (empty($number)) {
            return null;
        }

        // 1. Remove all non-numeric characters
        $cleanNumber = preg_replace('/[^0-9]/', '', (string) $number);

        // 2. Remove leading '00' (International standard prefix)
        if (str_starts_with($cleanNumber, '00')) {
            $cleanNumber = substr($cleanNumber, 2);
        }

        // 3. Handle UAE-specific logic (If you still want to prioritize it)
        // Convert local 05... to 9715...
        if (str_starts_with($cleanNumber, '05') && strlen($cleanNumber) === 10) {
            $cleanNumber = '971'.substr($cleanNumber, 1);
        }

        // 4. General Validation (ITU-T E.164 standard)
        // International numbers are usually 7 to 15 digits long.
        // We check that it doesn't start with 0 and fits length requirements.
        if (preg_match('/^[1-9][0-9]{6,14}$/', $cleanNumber)) {
            return $cleanNumber;
        }

        return null;
    }
}
