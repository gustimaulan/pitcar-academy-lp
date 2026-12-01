<?php

namespace App\Services\WhatsAppAi;

use App\Models\WaConversation;
use App\Models\WaMessage;
use App\Services\Kirimdev\KirimdevClient;
use Illuminate\Support\Facades\Log;

/**
 * Sends free-form text to a customer and keeps the audit row. The row is
 * written first (status queued) and the send is keyed by its id, so a retried
 * job can never send the same reply twice.
 */
class Sender
{
    public function __construct(private KirimdevClient $kirimdev) {}

    /** Creates the outbound row. Call deliver() to send it. */
    public function queue(WaConversation $conversation, string $text, string $sender, ?string $intent = null, array $extra = []): WaMessage
    {
        return $conversation->messages()->create([
            'direction' => WaMessage::OUT,
            'sender' => $sender,
            'type' => 'text',
            'body' => $text,
            'source' => 'api',
            'status' => WaMessage::QUEUED,
            'intent' => $intent,
            'sent_at' => now(),
            'processed_at' => now(),
            ...$extra,
        ]);
    }

    /**
     * Sends a queued row.
     *
     * @return bool true when sent. false when it can never be sent (window closed, rejected): the row says why.
     *
     * @throws SendFailedTemporarily when kirimdev is down or rate limiting; the caller retries the same row.
     */
    public function deliver(WaMessage $message): bool
    {
        if ($message->status === WaMessage::SENT) {
            return true;
        }

        $conversation = $message->conversation;

        if (! $this->kirimdev->configured()) {
            return $this->fail($message, 'KIRIMDEV_API_KEY atau KIRIMDEV_PHONE_NUMBER_ID belum diisi');
        }

        if (! $conversation->windowOpen()) {
            return $this->fail($message, 'Jendela 24 jam sudah tertutup; teks bebas tidak boleh dikirim');
        }

        $result = $this->kirimdev->sendText($conversation->phone, (string) $message->body, 'wa-out-'.$message->id, $conversation->phone_number_id);

        if ($result['ok']) {
            $message->update(['status' => WaMessage::SENT, 'kirim_id' => $result['id'], 'error' => null]);
            $conversation->forceFill([
                'last_message_at' => now(),
                'last_message_preview' => str((string) $message->body)->squish()->limit(160)->toString(),
            ])->save();

            return true;
        }

        if ($result['retry']) {
            $message->update(['error' => $result['error']]);

            throw new SendFailedTemporarily((string) $result['error']);
        }

        return $this->fail($message, (string) $result['error']);
    }

    private function fail(WaMessage $message, string $error): bool
    {
        $message->update(['status' => WaMessage::FAILED, 'error' => $error]);
        Log::warning('wa_ai.send_failed', ['conversation' => $message->wa_conversation_id, 'message' => $message->id, 'error' => $error]);

        return false;
    }
}
