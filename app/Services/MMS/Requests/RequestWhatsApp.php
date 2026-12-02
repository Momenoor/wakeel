<?php

namespace App\Services\MMS\Requests;

use App\Enums\NotificationChannel;
use App\Enums\NotificationType;
use App\Enums\RequestStatus;
use App\Enums\WhatsAppMessageStatus;
use App\Models\MatterRequest;
use App\Models\User;
use App\Models\WhatsAppTemplate;
use App\Services\Notifications\NotificationPreferences;
use App\Services\WhatsAppCloud;
use App\Services\WhatsAppService;
use Illuminate\Support\Collection;

/**
 * A request's WhatsApp message sent again by hand — when someone says it never came, or it failed: the report
 * (with its buttons) to the assistant's reviewers, the new request's message to the admins who get it on
 * WhatsApp. Each message is logged like the first (WhatsAppMessage), with who sent it.
 */
class RequestWhatsApp
{
    public const REVIEWER = 'reviewer';

    public const ADMIN = 'admin';

    public function __construct(private readonly ReportReviewWhatsApp $reviews) {}

    /** Still waiting for a decision, WhatsApp set up, and asked by whoever made it or may change requests. */
    public static function canResend(MatterRequest $request, ?User $user): bool
    {
        return $user !== null
            && in_array($request->status, [RequestStatus::PENDING, RequestStatus::DISPUTED], true)
            && WhatsAppCloud::configured()
            && ($user->getKey() === $request->request_by || $user->can('Update:MatterRequest'));
    }

    /**
     * Whom it can go to, as it went first: the assistant's reviewers for a report (with a template for it), and
     * the admins who get new requests on WhatsApp — each once, with a number WhatsApp can reach.
     *
     * @return Collection<int, array{user: User, role: string}> keyed by user id
     */
    public static function recipients(MatterRequest $request): Collection
    {
        $reviewers = ReportReviewWhatsApp::supports($request) && WhatsAppTemplate::default(WhatsAppTemplate::REPORT_REVIEW)
            ? ReportReviewWhatsApp::reviewersOf($request)
            : collect();

        $admins = NotificationPreferences::wanting(NotificationType::REQUEST_CREATED, BaseRequestService::admins($request->matter), NotificationChannel::WHATSAPP)
            ->filter(fn (User $user): bool => WhatsAppService::formatWhatsAppNumber($user->phone) !== null);

        return $reviewers->mapWithKeys(fn (User $user): array => [$user->getKey() => ['user' => $user, 'role' => self::REVIEWER]])
            ->union($admins->mapWithKeys(fn (User $user): array => [$user->getKey() => ['user' => $user, 'role' => self::ADMIN]]));
    }

    /**
     * Sent again to those chosen (user ids) among its recipients().
     *
     * @param  list<int|string>  $userIds
     * @return array{sent: int, failed: int}
     */
    public function resend(MatterRequest $request, array $userIds): array
    {
        $chosen = self::recipients($request)->only(array_map('intval', $userIds));
        $reviewerIds = $chosen->where('role', self::REVIEWER)->keys()->map(fn ($id): int => (int) $id)->values()->all();

        $result = ['sent' => 0, 'failed' => 0];

        if ($reviewerIds !== []) {
            $reviews = $this->reviews->send($request, $reviewerIds);
            $result['sent'] += $reviews['sent'];
            $result['failed'] += $reviews['failed'];
        }

        foreach ($chosen->where('role', self::ADMIN) as $recipient) {
            $message = WhatsAppService::notifyNewRequest($recipient['user'], $request);
            $message->status === WhatsAppMessageStatus::FAILED ? $result['failed']++ : $result['sent']++;
        }

        return $result;
    }
}
