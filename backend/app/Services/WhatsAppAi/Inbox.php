<?php

namespace App\Services\WhatsAppAi;

use App\Jobs\ReplyToWhatsApp;
use App\Models\Lead;
use App\Models\WaConversation;
use App\Models\WaMessage;
use App\Services\Kirimdev\WebhookMessage;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;

/**
 * Writes what kirimdev reports into wa_conversations and wa_messages, once.
 * Cheap and synchronous (a few inserts) so the webhook can answer fast; the
 * slow part, asking Claude, runs later in ReplyToWhatsApp.
 */
class Inbox
{
    // Sources of an outbound message that are programs of ours, not a person typing.
    private const AUTOMATED_SOURCES = ['api', 'broadcast', 'automation', 'workflow', 'bot'];

    private const STATUS_RANK = ['queued' => 0, 'pending' => 0, 'sent' => 1, 'delivered' => 2, 'read' => 3];

    /** Stores one message. Returns it, or null when kirimdev delivered it before. */
    public function ingest(WebhookMessage $m): ?WaMessage
    {
        $conversation = $this->conversationFor($m);

        return $m->isInbound() ? $this->inbound($conversation, $m) : $this->outbound($conversation, $m);
    }

    /** @param  array{id: string, status: string, error: ?string}  $status */
    public function applyStatus(array $status): void
    {
        $message = WaMessage::where('direction', WaMessage::OUT)
            ->where(fn ($q) => $q->where('provider_id', $status['id'])->orWhere('kirim_id', $status['id']))
            ->first();

        if ($message === null) {
            return;
        }

        if ($status['status'] === 'failed') {
            $message->update(['status' => WaMessage::FAILED, 'error' => $status['error'] ?: 'Gagal terkirim (kirimdev)']);

            return;
        }

        $rank = self::STATUS_RANK[$status['status']] ?? null;

        // Statuses arrive out of order; never step back from "read" to "delivered".
        if ($rank !== null && $rank > (self::STATUS_RANK[$message->status] ?? -1) && $message->status !== WaMessage::FAILED) {
            $message->update(['status' => $status['status']]);
        }
    }

    private function inbound(WaConversation $conversation, WebhookMessage $m): ?WaMessage
    {
        if ($m->providerId !== null && WaMessage::where('provider_id', $m->providerId)->exists()) {
            return null;
        }

        // A reaction is not a question.
        $needsAnswer = $m->type !== 'reaction';

        try {
            $message = $conversation->messages()->create([
                'direction' => WaMessage::IN,
                'sender' => WaMessage::CUSTOMER,
                'type' => $m->type,
                'body' => $m->body,
                'media_url' => $m->mediaUrl,
                'provider_id' => $m->providerId,
                'kirim_id' => $m->kirimId,
                'status' => WaMessage::RECEIVED,
                'sent_at' => $m->sentAt,
                'processed_at' => $needsAnswer ? null : now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            // Two deliveries of the same event at once; the other one won.
            return null;
        }

        $conversation->forceFill([
            'last_inbound_at' => $this->later($conversation->last_inbound_at, $m->sentAt),
            'last_message_at' => $this->later($conversation->last_message_at, $m->sentAt),
            'last_message_preview' => $needsAnswer ? str($m->body ?? '')->squish()->limit(160)->toString() : $conversation->last_message_preview,
        ])->save();

        return $message;
    }

    private function outbound(WaConversation $conversation, WebhookMessage $m): ?WaMessage
    {
        $existing = WaMessage::where('direction', WaMessage::OUT)->where(function ($q) use ($m) {
            $q->whereRaw('1 = 0');
            $m->providerId && $q->orWhere('provider_id', $m->providerId);
            $m->kirimId && $q->orWhere('kirim_id', $m->kirimId);
        })->first();

        // Our own send, echoed back: remember the wamid, and that is all.
        $existing ??= $this->ownSendWithoutIds($conversation, $m);

        if ($existing !== null) {
            $existing->forceFill(array_filter([
                'provider_id' => $existing->provider_id ?: $m->providerId,
                'kirim_id' => $existing->kirim_id ?: $m->kirimId,
                'source' => $existing->source ?: $m->source,
            ]));
            if ($existing->isDirty()) {
                $existing->save();
            }

            return null;
        }

        $human = $m->source === null || ! in_array(strtolower($m->source), self::AUTOMATED_SOURCES, true);

        try {
            $message = $conversation->messages()->create([
                'direction' => WaMessage::OUT,
                'sender' => $human ? WaMessage::TEAM : WaMessage::SYSTEM,
                'type' => $m->type,
                'body' => $m->body,
                'media_url' => $m->mediaUrl,
                'provider_id' => $m->providerId,
                'kirim_id' => $m->kirimId,
                'source' => $m->source,
                'status' => $m->status ?: WaMessage::SENT,
                'sent_at' => $m->sentAt,
                'processed_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        $update = [
            'last_message_at' => $this->later($conversation->last_message_at, $m->sentAt),
            'last_message_preview' => str($m->body ?? '')->squish()->limit(160)->toString(),
        ];

        if ($human) {
            // From now on the AI keeps out of this chat for a while (Settings::humanSilenceHours).
            $update['human_replied_at'] = $this->later($conversation->human_replied_at, $m->sentAt);
        }

        $conversation->forceFill($update)->save();

        return $message;
    }

    /**
     * The echo of a message we are still sending can arrive before the send
     * call has returned its ids. Match it on the text, so it is not mistaken
     * for a person typing.
     */
    private function ownSendWithoutIds(WaConversation $conversation, WebhookMessage $m): ?WaMessage
    {
        if ($m->body === null) {
            return null;
        }

        return $conversation->messages()
            ->where('direction', WaMessage::OUT)
            ->whereIn('sender', [WaMessage::AI, WaMessage::SYSTEM])
            ->whereNull('provider_id')
            ->where('created_at', '>=', now()->subMinutes(10))
            ->where('body', $m->body)
            ->latest('id')
            ->first();
    }

    private function conversationFor(WebhookMessage $m): WaConversation
    {
        $conversation = WaConversation::firstWhere('phone', $m->phone);

        if ($conversation === null) {
            try {
                $conversation = WaConversation::create(['phone' => $m->phone]);
            } catch (UniqueConstraintViolationException) {
                $conversation = WaConversation::where('phone', $m->phone)->firstOrFail();
            }
        }

        // Customers' own profile names are free text; keep what the panel shows short.
        $fill = array_filter([
            'name' => $m->isInbound() && $m->name ? mb_substr($m->name, 0, 120) : ($conversation->name ? null : ($m->name ? mb_substr($m->name, 0, 120) : null)),
            'phone_number_id' => $m->phoneNumberId,
            'kirim_conversation_id' => $m->conversationId,
            'kirim_contact_id' => $m->contactId,
        ]);

        if ($conversation->lead_id === null) {
            $fill['lead_id'] = $this->leadId($m->phone);
        }

        $conversation->fill(array_filter($fill));

        if ($conversation->isDirty()) {
            $conversation->save();
        }

        return $conversation;
    }

    private function leadId(string $phone): ?int
    {
        try {
            return Lead::where('whatsapp_normalized', $phone)->latest('id')->value('id');
        } catch (\Throwable $e) {
            Log::warning('wa_ai.lead_lookup_failed', ['error' => $e::class]);

            return null;
        }
    }

    private function later(?\DateTimeInterface $current, \DateTimeInterface $candidate): \DateTimeInterface
    {
        return $current === null || $candidate > $current ? $candidate : $current;
    }
}
