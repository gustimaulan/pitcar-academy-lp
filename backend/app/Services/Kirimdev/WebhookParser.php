<?php

namespace App\Services\Kirimdev;

use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;

/**
 * The only place that knows what a kirimdev webhook body looks like.
 *
 * Shapes, from https://docs.kirimdev.com/webhooks/events/ and /webhooks/payloads/ :
 *
 * - X-Kirim-Event: message.received. Meta's envelope: entry[].changes[].value.messages[]
 *   ({from, id, timestamp, type, text.body ...}), value.contacts[].profile.name,
 *   value.metadata.phone_number_id, plus kirim.{conversation_id, contact_id, message_id, labels, ...}.
 * - X-Kirim-Event: message.status. Meta's envelope: value.statuses[] ({id, status, errors[]}).
 * - X-Kirim-Event: message.sent. Kirimdev envelope {id, type, created_at, data}, where
 *   data.message = {id msg_*, provider_id wamid, type, body, to, source, status}.
 */
class WebhookParser
{
    private const PLACEHOLDERS = [
        'image' => '[gambar]',
        'video' => '[video]',
        'audio' => '[pesan suara atau audio]',
        'voice' => '[pesan suara]',
        'document' => '[dokumen]',
        'sticker' => '[stiker]',
        'location' => '[lokasi]',
        'contacts' => '[kontak]',
        'order' => '[pesanan katalog]',
    ];

    /**
     * @param  array<string, mixed>  $payload
     * @return array{messages: list<WebhookMessage>, statuses: list<array{id: string, status: string, error: ?string}>}
     */
    public function parse(?string $event, array $payload): array
    {
        $event = $event ?: $this->guessEvent($payload);

        return match ($event) {
            'message.received' => ['messages' => $this->received($payload), 'statuses' => []],
            'message.sent' => ['messages' => $this->sent($payload), 'statuses' => []],
            'message.status' => ['messages' => [], 'statuses' => $this->statuses($payload)],
            default => ['messages' => [], 'statuses' => []],
        };
    }

    /** @return list<WebhookMessage> */
    private function received(array $payload): array
    {
        $kirim = (array) ($payload['kirim'] ?? []);
        $out = [];

        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $value = (array) ($change['value'] ?? []);
                $contacts = (array) ($value['contacts'] ?? []);

                foreach ((array) ($value['messages'] ?? []) as $message) {
                    $message = (array) $message;
                    $phone = $this->digits($message['from'] ?? null)
                        ?? $this->digits(Arr::get(Arr::first($contacts, fn ($c) => ! empty($c['wa_id'])) ?? [], 'wa_id'))
                        ?? $this->digits(Arr::get($kirim, 'contact.phone_number'));

                    // A customer who hides their number (BSUID only) cannot be answered by phone.
                    if ($phone === null || empty($message['id'])) {
                        continue;
                    }

                    $type = (string) ($message['type'] ?? 'text');
                    [$body, $mediaUrl] = $this->content($type, $message, $kirim);

                    $out[] = new WebhookMessage(
                        direction: 'in',
                        phone: $phone,
                        type: $type,
                        body: $body,
                        sentAt: $this->time($message['timestamp'] ?? null),
                        providerId: (string) $message['id'],
                        kirimId: $this->str(Arr::get($kirim, 'message_id')),
                        name: $this->str(Arr::get($contacts, '0.profile.name')) ?? $this->str(Arr::get($kirim, 'contact.name')),
                        mediaUrl: $mediaUrl,
                        conversationId: $this->str(Arr::get($kirim, 'conversation_id')),
                        contactId: $this->str(Arr::get($kirim, 'contact_id')),
                        phoneNumberId: $this->str(Arr::get($value, 'metadata.phone_number_id')) ?? $this->str(Arr::get($kirim, 'phone_number_id')),
                    );
                }
            }
        }

        return $out;
    }

    /** @return list<WebhookMessage> */
    private function sent(array $payload): array
    {
        $data = (array) ($payload['data'] ?? []);
        $message = (array) ($data['message'] ?? []);
        $phone = $this->digits($message['to'] ?? null) ?? $this->digits(Arr::get($data, 'contact.phone_number'));

        if ($phone === null || (empty($message['id']) && empty($message['provider_id']))) {
            return [];
        }

        $type = (string) ($message['type'] ?? 'text');

        return [new WebhookMessage(
            direction: 'out',
            phone: $phone,
            type: $type,
            body: $this->str($message['body'] ?? null) ?? (self::PLACEHOLDERS[$type] ?? null),
            sentAt: $this->time($data['timestamp'] ?? $payload['created_at'] ?? null),
            providerId: $this->str($message['provider_id'] ?? null),
            kirimId: $this->str($message['id'] ?? null),
            name: $this->str(Arr::get($data, 'contact.name')),
            mediaUrl: $this->str($message['media_url'] ?? null),
            source: $this->str($message['source'] ?? null),
            status: $this->str($message['status'] ?? null),
            conversationId: $this->str(Arr::get($data, 'conversation.id')),
            contactId: $this->str(Arr::get($data, 'contact.id')),
            phoneNumberId: $this->str(Arr::get($data, 'meta.phone_number_id')) ?? $this->str(Arr::get($data, 'session')),
        )];
    }

    /** @return list<array{id: string, status: string, error: ?string}> */
    private function statuses(array $payload): array
    {
        $out = [];

        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                foreach ((array) Arr::get((array) $change, 'value.statuses', []) as $status) {
                    if (empty($status['id']) || empty($status['status'])) {
                        continue;
                    }

                    $error = Arr::get((array) $status, 'errors.0');
                    $out[] = [
                        'id' => (string) $status['id'],
                        'status' => (string) $status['status'],
                        'error' => $error ? trim(($error['code'] ?? '').' '.($error['title'] ?? $error['message'] ?? '')) : null,
                    ];
                }
            }
        }

        return $out;
    }

    /** @return array{0: ?string, 1: ?string} body text and hosted media url */
    private function content(string $type, array $message, array $kirim): array
    {
        $mediaUrl = in_array($type, ['image', 'video', 'audio', 'document', 'sticker'], true) ? $this->str(Arr::get($kirim, 'media_url')) : null;

        switch ($type) {
            case 'text':
                return [$this->str(Arr::get($message, 'text.body')), null];
            case 'interactive':
                $reply = Arr::get($message, 'interactive.button_reply') ?? Arr::get($message, 'interactive.list_reply') ?? [];

                return [$this->str($reply['title'] ?? null), null];
            case 'button':
                return [$this->str(Arr::get($message, 'button.text')), null];
            case 'reaction':
                return ['[reaksi '.(Arr::get($message, 'reaction.emoji') ?: 'dihapus').']', null];
            case 'audio':
                $label = Arr::get($message, 'audio.voice') ? self::PLACEHOLDERS['voice'] : self::PLACEHOLDERS['audio'];

                return [$label, $mediaUrl];
            default:
                $label = self::PLACEHOLDERS[$type] ?? '['.$type.']';
                $caption = $this->str(Arr::get($message, $type.'.caption'));

                return [$caption ? $label.' '.$caption : $label, $mediaUrl];
        }
    }

    private function guessEvent(array $payload): ?string
    {
        if (($payload['type'] ?? null) === 'message.sent') {
            return 'message.sent';
        }

        $value = Arr::get($payload, 'entry.0.changes.0.value', []);

        return match (true) {
            ! empty($value['messages']) => 'message.received',
            ! empty($value['statuses']) => 'message.status',
            default => null,
        };
    }

    private function digits(mixed $value): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $value) ?? '';

        return strlen($digits) >= 6 && strlen($digits) <= 20 ? $digits : null;
    }

    private function str(mixed $value): ?string
    {
        return is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
    }

    private function time(mixed $value): CarbonImmutable
    {
        if (is_numeric($value)) {
            return CarbonImmutable::createFromTimestampUTC((int) $value);
        }

        try {
            return $value ? CarbonImmutable::parse((string) $value) : CarbonImmutable::now();
        } catch (\Throwable) {
            return CarbonImmutable::now();
        }
    }
}
