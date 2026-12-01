<?php

namespace Tests\Unit\WhatsAppAi;

use App\Services\Kirimdev\WebhookParser;
use App\Services\Kirimdev\WebhookSignature;
use App\Services\WhatsAppAi\HandoffTriggers;
use App\Services\WhatsAppAi\ReplyGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The payload shapes come from https://docs.kirimdev.com/webhooks/payloads/ ; the fixtures are copies of them. */
class ParserAndGuardTest extends TestCase
{
    private function fixture(string $name): array
    {
        return json_decode(file_get_contents(__DIR__.'/../../Fixtures/kirimdev/'.$name.'.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_it_reads_an_inbound_text_message(): void
    {
        [$m] = (new WebhookParser)->parse('message.received', $this->fixture('message_received_text'))['messages'];

        $this->assertTrue($m->isInbound());
        $this->assertTrue($m->isText());
        $this->assertSame('628111111111', $m->phone);
        $this->assertSame('wamid.TEXT0001', $m->providerId);
        $this->assertSame('Halo, kelas AC mobil harganya berapa?', $m->body);
        $this->assertSame('John Doe', $m->name);
        $this->assertSame(1716480000, $m->sentAt->getTimestamp());
        $this->assertSame('106540352242922', $m->phoneNumberId);
        $this->assertSame('cnv_01HXYZABCDEFGHJKMNPQRSTVWX', $m->conversationId);
        $this->assertSame('ctc_01HXYZABCDEFGHJKMNPQRSTVWX', $m->contactId);
    }

    public function test_it_guesses_the_event_from_the_body_when_the_header_is_missing(): void
    {
        $this->assertCount(1, (new WebhookParser)->parse(null, $this->fixture('message_received_text'))['messages']);
        $this->assertCount(1, (new WebhookParser)->parse(null, $this->fixture('message_sent_dashboard'))['messages']);
        $this->assertCount(1, (new WebhookParser)->parse(null, $this->fixture('message_status_failed'))['statuses']);
    }

    public function test_media_becomes_a_placeholder_the_ai_can_read(): void
    {
        [$image] = (new WebhookParser)->parse('message.received', $this->fixture('message_received_image'))['messages'];
        $this->assertSame('[gambar] Bukti transfer', $image->body);
        $this->assertFalse($image->isText());
        $this->assertSame('https://media.kirimdev.com/whatsapp/acc/msg/bukti-transfer.jpg', $image->mediaUrl);

        [$voice] = (new WebhookParser)->parse('message.received', $this->fixture('message_received_voice'))['messages'];
        $this->assertSame('[pesan suara]', $voice->body);
        $this->assertFalse($voice->isText());
    }

    public function test_taps_on_buttons_and_lists_count_as_text(): void
    {
        $payload = $this->fixture('message_received_text');
        $payload['entry'][0]['changes'][0]['value']['messages'][0] = [
            'from' => '628111111111', 'id' => 'wamid.BTN', 'timestamp' => '1716480000', 'type' => 'interactive',
            'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'b1', 'title' => 'Lihat harga']],
        ];

        [$m] = (new WebhookParser)->parse('message.received', $payload)['messages'];

        $this->assertTrue($m->isText());
        $this->assertSame('Lihat harga', $m->body);
    }

    public function test_it_reads_an_outbound_echo(): void
    {
        [$m] = (new WebhookParser)->parse('message.sent', $this->fixture('message_sent_dashboard'))['messages'];

        $this->assertFalse($m->isInbound());
        $this->assertSame('628111111111', $m->phone);
        $this->assertSame('wamid.TEAM0001', $m->providerId);
        $this->assertSame('msg_01HXYZTEAM00000000000000AA', $m->kirimId);
        $this->assertSame('dashboard', $m->source);
        $this->assertSame('106540352242922', $m->phoneNumberId);
    }

    public function test_it_reads_a_failed_status(): void
    {
        $parsed = (new WebhookParser)->parse('message.status', $this->fixture('message_status_failed'));

        $this->assertSame([['id' => 'wamid.OURS0001', 'status' => 'failed', 'error' => '131047 Re-engagement message']], $parsed['statuses']);
        $this->assertSame([], $parsed['messages']);
    }

    public function test_a_customer_without_a_phone_number_is_skipped_not_guessed(): void
    {
        $payload = $this->fixture('message_received_text');
        unset($payload['entry'][0]['changes'][0]['value']['messages'][0]['from'], $payload['entry'][0]['changes'][0]['value']['contacts'][0]['wa_id'], $payload['kirim']['contact']['phone_number']);

        $this->assertSame([], (new WebhookParser)->parse('message.received', $payload)['messages']);
    }

    public function test_signature_scheme(): void
    {
        $body = '{"a":1}';
        $now = 1_800_000_000;
        $header = WebhookSignature::sign($body, 'sekret', $now);

        $this->assertTrue(WebhookSignature::valid($body, $header, ['sekret'], 300, $now + 10));
        $this->assertTrue(WebhookSignature::valid($body, $header.',v1=00ff', ['sekret'], 300, $now), 'any v1 may match');
        $this->assertTrue(WebhookSignature::valid($body, $header, ['other', 'sekret'], 300, $now), 'any secret may match');
        $this->assertFalse(WebhookSignature::valid($body, $header, ['sekret'], 300, $now + 301), 'too old');
        $this->assertFalse(WebhookSignature::valid($body.' ', $header, ['sekret'], 300, $now), 'body changed');
        $this->assertFalse(WebhookSignature::valid($body, $header, ['other'], 300, $now));
        $this->assertFalse(WebhookSignature::valid($body, $header, [''], 300, $now), 'no secret never matches');
        $this->assertFalse(WebhookSignature::valid($body, null, ['sekret'], 300, $now));
        // The documented formula, written out: hex(HMAC-SHA256("{t}.{body}", secret)).
        $this->assertSame('t='.$now.',v1='.hash_hmac('sha256', $now.'.'.$body, 'sekret'), $header);
    }

    #[DataProvider('triggers')]
    public function test_handoff_triggers(string $text, ?string $reason): void
    {
        $this->assertSame($reason, HandoffTriggers::match($text));
    }

    public static function triggers(): array
    {
        return [
            ['Kelas AC harganya berapa?', null],
            ['bisa 2 orang ikut pelatihan offline?', null],
            ['Saya mau refund', 'refund'],
            ['uang saya kembali nggak?', 'refund'],
            ['Saya kecewa banget', 'komplain'],
            ['ini penipuan ya', 'komplain'],
            ['sudah bayar tapi belum dapat akses', 'pembayaran_bermasalah'],
            ['minta CS dong', 'minta_cs'],
            ['mau bicara dengan admin', 'minta_cs'],
            ['bisa telepon konsultan?', 'minta_cs'],
        ];
    }

    public function test_reply_formatting(): void
    {
        $guard = new ReplyGuard;

        $this->assertSame('Halo kak, ini kelasnya, murah.', $guard->format("Halo kak \u{2014} ini kelasnya \u{2013} murah."));
        $this->assertSame('Jam 08.00-17.00', $guard->format("Jam 08.00\u{2013}17.00"));
        $this->assertSame("Kelas AC\nHarga *Rp149.000*", $guard->format("## Kelas AC\nHarga **Rp149.000**"));
        $this->assertStringNotContainsString("\u{2014}", $guard->format('a — b — c'));
        $this->assertLessThanOrEqual(ReplyGuard::MAX_CHARS, mb_strlen($guard->format(str_repeat('Kalimat panjang. ', 200))));
    }
}
