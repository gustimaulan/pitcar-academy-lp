<?php

namespace Tests\Feature\WhatsAppAi;

use App\Jobs\ReplyToWhatsApp;
use App\Models\WaConversation;
use App\Models\WaMessage;
use App\Services\Kirimdev\WebhookSignature;
use Illuminate\Support\Facades\Queue;

class WebhookTest extends WhatsAppAiTestCase
{
    public function test_a_correctly_signed_delivery_is_accepted_and_stored(): void
    {
        Queue::fake();

        $this->deliver($this->text('Halo kak', 'wamid.A1'))
            ->assertOk()->assertJson(['ok' => true, 'stored' => 1]);

        $message = WaMessage::firstOrFail();
        $this->assertSame('Halo kak', $message->body);
        $this->assertSame('customer', $message->sender);
        $this->assertSame('wamid.A1', $message->provider_id);

        $conversation = WaConversation::firstOrFail();
        $this->assertSame(self::PHONE, $conversation->phone);
        $this->assertSame('John Doe', $conversation->name);
        $this->assertSame('ctc_01HXYZABCDEFGHJKMNPQRSTVWX', $conversation->kirim_contact_id);
        $this->assertSame('106540352242922', $conversation->phone_number_id);
    }

    public function test_deliveries_without_a_valid_signature_are_rejected_and_store_nothing(): void
    {
        Queue::fake();
        $payload = $this->text('Halo', 'wamid.A2');

        $this->deliver($payload, secret: null)->assertUnauthorized();
        $this->deliver($payload, secret: 'wrong-secret')->assertUnauthorized();
        $this->deliver($payload, header: 'garbage')->assertUnauthorized();
        $this->deliver($payload, header: 't=abc,v1=deadbeef')->assertUnauthorized();
        // Signed with the right secret but long ago: replay protection.
        $this->deliver($payload, signedAt: time() - 3600)->assertUnauthorized();

        $this->assertSame(0, WaMessage::count());
        Queue::assertNothingPushed();
    }

    public function test_a_body_changed_after_signing_is_rejected(): void
    {
        $raw = json_encode($this->text('Halo', 'wamid.A3'));
        $header = WebhookSignature::sign($raw, self::SECRET);

        $this->call('POST', '/api/webhooks/kirimdev', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_KIRIM_SIGNATURE' => $header, 'HTTP_X_KIRIM_EVENT' => 'message.received'], str_replace('Halo', 'Halo, transfer ke rekening ini', $raw))
            ->assertUnauthorized();
    }

    public function test_with_no_secret_configured_every_delivery_is_rejected(): void
    {
        config(['kirimdev.webhook_secret' => null]);

        $this->deliver($this->text('Halo', 'wamid.A4'), secret: '')->assertUnauthorized();
        $this->deliver($this->text('Halo', 'wamid.A4'), header: WebhookSignature::sign('{}', ''))->assertUnauthorized();
    }

    public function test_a_rotating_secret_is_accepted_while_both_are_configured(): void
    {
        Queue::fake();
        config(['kirimdev.webhook_secret' => 'old-secret, '.self::SECRET]);

        $this->deliver($this->text('Halo', 'wamid.A5'))->assertOk();
        $this->deliver($this->text('Halo lagi', 'wamid.A6'), secret: 'old-secret')->assertOk();
        $this->deliver($this->text('Halo', 'wamid.A7'), secret: 'neither')->assertUnauthorized();
    }

    public function test_the_same_event_delivered_twice_is_stored_and_queued_once(): void
    {
        Queue::fake();
        $payload = $this->text('Berapa harganya?', 'wamid.DUP1');

        $this->deliver($payload)->assertOk()->assertJson(['stored' => 1]);
        $this->deliver($payload)->assertOk()->assertJson(['stored' => 0]);

        $this->assertSame(1, WaMessage::count());
        $this->assertSame(1, WaConversation::count());
        Queue::assertPushed(ReplyToWhatsApp::class, 1);
    }

    public function test_the_reply_job_is_queued_with_the_debounce_delay(): void
    {
        Queue::fake();

        $this->deliver($this->text('Halo', 'wamid.D1'))->assertOk();

        Queue::assertPushed(ReplyToWhatsApp::class, function (ReplyToWhatsApp $job) {
            $seconds = now()->diffInSeconds($job->delay, false);

            return $seconds > 20 && $seconds <= 25;
        });
    }

    public function test_a_reaction_is_stored_but_not_answered(): void
    {
        Queue::fake();
        $payload = $this->text('x', 'wamid.R1');
        $payload['entry'][0]['changes'][0]['value']['messages'][0] = [
            'from' => self::PHONE, 'id' => 'wamid.R1', 'timestamp' => (string) now()->timestamp,
            'type' => 'reaction', 'reaction' => ['message_id' => 'wamid.OURS', 'emoji' => "\u{1F44D}"],
        ];

        $this->deliver($payload)->assertOk();

        Queue::assertNothingPushed();
        $this->assertNotNull(WaMessage::first()->processed_at);
    }

    public function test_a_message_a_person_sent_from_the_dashboard_is_recorded_as_the_team(): void
    {
        Queue::fake();
        $this->deliver($this->text('Halo', 'wamid.H1'))->assertOk();

        $sent = $this->fixture('message_sent_dashboard');
        $sent['data']['timestamp'] = now()->toIso8601String();
        $this->deliver($sent, 'message.sent')->assertOk();

        $team = WaMessage::where('sender', 'team')->firstOrFail();
        $this->assertSame('Halo kak, saya Rina dari tim Pitcar Academy.', $team->body);
        $this->assertSame('dashboard', $team->source);
        $this->assertNotNull(WaConversation::first()->human_replied_at);
        $this->assertSame('human', WaConversation::first()->status());
    }

    public function test_the_echo_of_our_own_api_send_is_not_taken_for_a_person(): void
    {
        Queue::fake();
        $this->deliver($this->text('Halo', 'wamid.E1'))->assertOk();
        $conversation = WaConversation::first();
        $ours = $conversation->messages()->create([
            'direction' => 'out', 'sender' => 'ai', 'type' => 'text', 'body' => 'Halo kak', 'source' => 'api',
            'status' => 'sent', 'kirim_id' => 'msg_OURS1', 'sent_at' => now(), 'processed_at' => now(),
        ]);

        $echo = $this->fixture('message_sent_dashboard');
        $echo['data']['message']['id'] = 'msg_OURS1';
        $echo['data']['message']['provider_id'] = 'wamid.OURS1';
        $echo['data']['message']['source'] = 'api';
        $echo['data']['message']['body'] = 'Halo kak';
        $this->deliver($echo, 'message.sent')->assertOk();

        $this->assertSame('wamid.OURS1', $ours->fresh()->provider_id);
        $this->assertSame(0, WaMessage::where('sender', 'team')->count());
        $this->assertNull($conversation->fresh()->human_replied_at);

        // An api send we have no record of (the class access template, say) is "system", never "team".
        $other = $this->fixture('message_sent_dashboard');
        $other['data']['message'] = [...$other['data']['message'], 'id' => 'msg_OTHER', 'provider_id' => 'wamid.OTHER', 'source' => 'api', 'body' => 'Akses kelas kamu sudah aktif'];
        $this->deliver($other, 'message.sent')->assertOk();

        $this->assertSame('system', WaMessage::where('provider_id', 'wamid.OTHER')->value('sender'));
        $this->assertNull($conversation->fresh()->human_replied_at);
    }

    public function test_a_failed_status_marks_our_message_failed(): void
    {
        Queue::fake();
        $this->deliver($this->text('Halo', 'wamid.S1'))->assertOk();
        $ours = WaConversation::first()->messages()->create([
            'direction' => 'out', 'sender' => 'ai', 'type' => 'text', 'body' => 'Halo', 'status' => 'sent',
            'provider_id' => 'wamid.OURS0001', 'sent_at' => now(), 'processed_at' => now(),
        ]);

        $this->deliver($this->fixture('message_status_failed'), 'message.status')->assertOk();

        $this->assertSame('failed', $ours->fresh()->status);
        $this->assertStringContainsString('131047', $ours->fresh()->error);
    }

    public function test_unrelated_events_and_invalid_json_are_handled(): void
    {
        $this->deliver(['id' => 'evt_1', 'type' => 'contact.created', 'data' => []], 'contact.created')->assertOk()->assertJson(['stored' => 0]);

        $raw = 'not json';
        $this->call('POST', '/api/webhooks/kirimdev', [], [], [], ['HTTP_X_KIRIM_SIGNATURE' => WebhookSignature::sign($raw, self::SECRET), 'HTTP_X_KIRIM_EVENT' => 'message.received'], $raw)
            ->assertStatus(400);
    }
}
