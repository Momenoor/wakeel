<?php

namespace App\Http\Controllers;

use App\Models\WhatsAppMessage;
use App\Services\MMS\Letters\MinutesSignedCopies;
use App\Services\MMS\Requests\ReportReviewWhatsApp;
use App\Services\WhatsAppCloud;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

use function Illuminate\Support\defer;

/**
 * Meta's WhatsApp webhook (set in the Meta app as the callback URL, with
 * the verify token from WhatsApp settings; subscribed to "messages", which
 * also brings the status of each message sent: delivered, read, failed).
 *
 * GET  — Meta checking the URL: the challenge back, for the right token.
 * POST — messages people sent in, signed with the app secret: a file sent
 *        back on minutes sent for signature is taken in, and so are the buttons
 *        and replies of a report being reviewed — after the answer has gone, as
 *        Meta wants one within seconds.
 */
class WhatsAppWebhookController extends Controller
{
    public function verify(Request $request): Response
    {
        // PHP reads "hub.mode" as "hub_mode".
        abort_unless($request->query('hub_mode') === 'subscribe'
            && hash_equals(WhatsAppCloud::verifyToken(), (string) $request->query('hub_verify_token')), 403);

        return response((string) $request->query('hub_challenge'), 200, ['Content-Type' => 'text/plain']);
    }

    public function receive(Request $request, MinutesSignedCopies $copies, ReportReviewWhatsApp $reviews): Response
    {
        abort_unless(WhatsAppCloud::validSignature($request->getContent(), $request->header('X-Hub-Signature-256')), 403);

        $changes = collect($request->input('entry', []))
            ->flatMap(fn ($entry) => (array) ($entry['changes'] ?? []));

        $messages = $changes
            ->flatMap(fn ($change) => (array) ($change['value']['messages'] ?? []))
            ->filter(fn ($message) => is_array($message))
            ->values()
            ->all();

        // What became of the messages sent from here: sent, delivered, read, failed — a row each, quick enough to
        // note before answering.
        $changes
            ->flatMap(fn ($change) => (array) ($change['value']['statuses'] ?? []))
            ->filter(fn ($status) => is_array($status))
            ->each(function (array $status): void {
                try {
                    WhatsAppMessage::applyStatus($status);
                } catch (\Throwable $e) {
                    Log::error('WhatsApp status not taken in', ['id' => $status['id'] ?? null, 'error' => $e->getMessage()]);
                }
            });

        if ($messages !== []) {
            defer(function () use ($messages, $copies, $reviews) {
                foreach ($messages as $message) {
                    try {
                        // A report being reviewed (a button, or the text of a rejection) first; anything else may be a signed copy.
                        // A review's button or the comment it asked for; a signed copy of minutes; else, from a reviewer
                        // with a report waiting, held for the next decision they press.
                        $reviews->receive($message) || $copies->receive($message) || $reviews->hold($message);
                    } catch (\Throwable $e) {
                        Log::error('WhatsApp message not taken in', ['id' => $message['id'] ?? null, 'error' => $e->getMessage()]);
                    }
                }
            });
        }

        return response('ok');
    }
}
