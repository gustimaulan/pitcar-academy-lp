<?php

namespace App\Services\Kirimdev;

use Carbon\CarbonImmutable;

/** One WhatsApp message as a kirimdev webhook reported it, already stripped of provider specifics. */
final class WebhookMessage
{
    public function __construct(
        public readonly string $direction, // 'in' (customer wrote) | 'out' (someone wrote from our number)
        public readonly string $phone, // the customer's number, digits only
        public readonly string $type, // text | interactive | button | image | audio | ... | reaction
        public readonly ?string $body,
        public readonly CarbonImmutable $sentAt,
        public readonly ?string $providerId = null, // wamid.*, the dedupe key
        public readonly ?string $kirimId = null, // msg_*
        public readonly ?string $name = null,
        public readonly ?string $mediaUrl = null,
        public readonly ?string $source = null, // outbound only: api | dashboard | app | broadcast ...
        public readonly ?string $status = null,
        public readonly ?string $conversationId = null, // cnv_*
        public readonly ?string $contactId = null, // ctc_*
        public readonly ?string $phoneNumberId = null,
    ) {}

    public function isInbound(): bool
    {
        return $this->direction === 'in';
    }

    /** Text the AI can read: typed text and taps on buttons or lists. */
    public function isText(): bool
    {
        return in_array($this->type, ['text', 'interactive', 'button'], true);
    }
}
