<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ReplyToWhatsApp;
use App\Services\Kirimdev\WebhookParser;
use App\Services\Kirimdev\WebhookSignature;
use App\Services\WhatsAppAi\Inbox;
use App\Services\WhatsAppAi\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Receives kirimdev's webhooks (https://docs.kirimdev.com/guides/webhooks/).
 * The signature is the only gate. The answer is 2xx as soon as the messages
 * are stored; Claude runs later on the queue.
 */
class KirimdevWebhookController extends Controller
{
    public function __invoke(Request $request, WebhookParser $parser, Inbox $inbox): JsonResponse
    {
        $secrets = array_map('trim', explode(',', (string) config('kirimdev.webhook_secret')));
        $raw = $request->getContent();

        // The HMAC is over the raw bytes; nothing is parsed before it is checked.
        if (! WebhookSignature::valid($raw, $request->header('X-Kirim-Signature'), $secrets, (int) config('kirimdev.webhook_tolerance'))) {
            // Never the secret or the signature: enough to tell a wrong secret from a wrong URL.
            Log::warning('kirimdev webhook rejected', [
                'event' => $request->header('X-Kirim-Event'),
                'has_signature' => $request->hasHeader('X-Kirim-Signature'),
                'secret_configured' => array_filter($secrets) !== [],
            ]);

            return response()->json(['message' => 'Invalid signature.'], 401);
        }

        $payload = json_decode($raw, true);

        if (! is_array($payload)) {
            return response()->json(['message' => 'Invalid JSON.'], 400);
        }

        $event = $request->header('X-Kirim-Event');
        $parsed = $parser->parse($event, $payload);

        // A failure here is a 500 on purpose: kirimdev retries for about a day, and nothing is lost.
        foreach ($parsed['statuses'] as $status) {
            $inbox->applyStatus($status);
        }

        $stored = 0;

        foreach ($parsed['messages'] as $message) {
            $row = $inbox->ingest($message);

            if ($row === null) {
                continue; // a retry of something already stored
            }

            $stored++;

            if ($message->isInbound() && $row->processed_at === null) {
                $this->queueReply($row->wa_conversation_id, $row->id);
            }
        }

        return response()->json(['ok' => true, 'event' => $event, 'stored' => $stored]);
    }

    /** One delayed job per message; only the newest does the work. Never fails the webhook. */
    private function queueReply(int $conversationId, int $messageId): void
    {
        try {
            // Always queued, even when the AI is off or the chat is handed off: the job is where every skip rule
            // lives, logs its reason, and marks the message as seen so it never resurfaces later.
            ReplyToWhatsApp::dispatch($conversationId, $messageId)->delay(now()->addSeconds(Settings::debounceSeconds()));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
