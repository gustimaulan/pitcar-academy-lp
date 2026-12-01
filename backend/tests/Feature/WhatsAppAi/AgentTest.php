<?php

namespace Tests\Feature\WhatsAppAi;

use App\Jobs\ReplyToWhatsApp;
use App\Models\AppSetting;
use App\Models\Voucher;
use App\Models\WaConversation;
use App\Models\WaMessage;
use App\Services\WhatsAppAi\Agent;
use App\Services\WhatsAppAi\Handoff;
use App\Services\WhatsAppAi\Sender;
use App\Services\WhatsAppAi\SendFailedTemporarily;
use App\Services\WhatsAppAi\Settings;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/** Runs on the sync queue: a webhook delivery goes all the way to the (faked) kirimdev send. */
class AgentTest extends WhatsAppAiTestCase
{
    private function conversation(): WaConversation
    {
        return WaConversation::where('phone', self::PHONE)->firstOrFail();
    }

    // ---- answering -------------------------------------------------------

    public function test_it_answers_a_question_and_sends_the_reply_through_kirimdev(): void
    {
        $this->fakeKirimdev();
        $this->claude->script = [['intent' => 'harga', 'reply_text' => "Kelas AC Mobil \u{2014} *Rp149.000*, sekali bayar.\nLink: https://academy.pitcar.co.id/checkout/?kelas=kelas-online-ac", 'handoff' => false]];

        $this->deliver($this->text('Kelas AC harganya berapa?', 'wamid.Q1'))->assertOk();

        $this->assertCount(1, $this->claude->calls);
        $sent = $this->sentTexts();
        $this->assertCount(1, $sent);
        $this->assertSame('+'.self::PHONE, $sent[0]['to']);
        $this->assertSame('text', $sent[0]['type']);
        $this->assertStringNotContainsString("\u{2014}", $sent[0]['text']['body']);
        $this->assertStringContainsString('Rp149.000', $sent[0]['text']['body']);

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/106540352242922/messages') && $r->hasHeader('Idempotency-Key') && $r->hasHeader('Authorization', 'Bearer key_test'));

        $out = WaMessage::where('direction', 'out')->firstOrFail();
        $this->assertSame('ai', $out->sender);
        $this->assertSame('harga', $out->intent);
        $this->assertSame('sent', $out->status);
        $this->assertSame(900, $out->input_tokens);
        $this->assertNotNull(WaMessage::where('direction', 'in')->first()->processed_at);
        $this->assertSame('ai', $this->conversation()->status());
    }

    public function test_the_prompt_is_built_from_live_data_and_the_static_part_is_cache_marked(): void
    {
        $this->fakeKirimdev();

        $this->deliver($this->text('Halo', 'wamid.P1'))->assertOk();

        $call = $this->claude->calls[0];
        [$rules, $catalogue, $volatile] = $call['system'];

        $this->assertArrayNotHasKey('cacheControl', $rules);
        $this->assertSame(['type' => 'ephemeral'], $catalogue['cacheControl']);
        $this->assertArrayNotHasKey('cacheControl', $volatile);
        $this->assertStringContainsString('Kelas AC Mobil', $catalogue['text']);
        $this->assertStringContainsString('Rp149.000', $catalogue['text']);
        $this->assertStringContainsString('harga coret Rp299.000', $catalogue['text']);
        $this->assertStringContainsString('https://academy.pitcar.co.id/checkout/?kelas=kelas-online-ac', $catalogue['text']);
        $this->assertStringContainsString('Privat', $catalogue['text']);
        $this->assertStringContainsString('TIDAK boleh kamu sebut: harga', $catalogue['text']);
        // Nothing volatile in the cached block, or the cache would never hit.
        $this->assertStringNotContainsString('WIB', $catalogue['text']);
        $this->assertStringContainsString('WIB', $volatile['text']);
        $this->assertSame('balas_pelanggan', $call['tool']['name']);
        $this->assertSame(['intent', 'reply_text', 'handoff'], $call['tool']['inputSchema']['required']);
    }

    public function test_payment_methods_are_never_promised_unless_configured(): void
    {
        $this->fakeKirimdev();
        $this->deliver($this->text('Bisa bayar pakai apa?', 'wamid.M1'))->assertOk();
        $none = $this->claude->calls[0]['system'][1]['text'];
        $this->assertStringContainsString('Jangan menyebut metode tertentu', $none);
        $this->assertStringNotContainsString('Metode yang tersedia', $none);

        config(['doku.payment_methods' => ['QRIS', 'VIRTUAL_ACCOUNT_BCA']]);
        $this->deliver($this->text('Bisa bayar pakai apa?', 'wamid.M2'))->assertOk();
        $this->assertStringContainsString('Metode yang tersedia: QRIS, Virtual Account BCA', $this->claude->calls[1]['system'][1]['text']);

        Settings::put('payment_note', 'Pembayaran lewat Virtual Account.');
        $this->deliver($this->text('Cara bayar?', 'wamid.M3'))->assertOk();
        $this->assertStringContainsString('Pembayaran lewat Virtual Account.', $this->claude->calls[2]['system'][1]['text']);

        config(['doku.client_id' => null]);
        $this->deliver($this->text('Cara bayar?', 'wamid.M4'))->assertOk();
        $this->assertStringContainsString('Pembayaran online sedang tidak bisa dipakai', $this->claude->calls[3]['system'][1]['text']);
    }

    public function test_only_public_vouchers_that_work_now_reach_the_prompt(): void
    {
        $this->fakeKirimdev();
        Voucher::create(['code' => 'HEMAT20', 'label' => 'Diskon 20 persen', 'type' => 'percent', 'amount' => 20, 'is_active' => true, 'show_at_checkout' => true]);
        Voucher::create(['code' => 'RAHASIA', 'label' => 'Khusus mitra', 'type' => 'fixed', 'amount' => 50000, 'is_active' => true, 'show_at_checkout' => false]);
        Voucher::create(['code' => 'LEWAT', 'label' => 'Sudah berakhir', 'type' => 'fixed', 'amount' => 10000, 'is_active' => true, 'show_at_checkout' => true, 'ends_at' => now()->subDay()]);

        $this->deliver($this->text('Ada promo?', 'wamid.V1'))->assertOk();

        $volatile = $this->claude->calls[0]['system'][2]['text'];
        $this->assertStringContainsString('HEMAT20', $volatile);
        $this->assertStringContainsString('jadi Rp119.200', $volatile);
        $this->assertStringContainsString('&voucher=HEMAT20', $volatile);
        $this->assertStringNotContainsString('RAHASIA', $volatile);
        $this->assertStringNotContainsString('LEWAT', $volatile);
    }

    public function test_a_reply_with_a_link_we_do_not_know_is_not_sent_and_the_chat_is_handed_off(): void
    {
        $this->fakeKirimdev();
        $this->claude->script = [['intent' => 'minta_link', 'reply_text' => 'Beli di https://pitcar-promo.example/checkout ya kak', 'handoff' => false]];

        $this->deliver($this->text('Minta link belinya', 'wamid.L1'))->assertOk();

        $this->assertStringNotContainsString('pitcar-promo', json_encode($this->sentTexts()));
        $this->assertSame('tidak_yakin', $this->conversation()->handoff_reason);
    }

    public function test_a_voucher_code_the_ai_made_up_is_refused_but_a_real_one_passes(): void
    {
        $this->fakeKirimdev();
        Voucher::create(['code' => 'HEMAT20', 'label' => 'Diskon 20 persen', 'type' => 'percent', 'amount' => 20, 'is_active' => true, 'show_at_checkout' => true]);
        $this->claude->script = [['intent' => 'voucher', 'reply_text' => 'Pakai https://academy.pitcar.co.id/checkout/?kelas=kelas-online-ac&voucher=HEMAT20', 'handoff' => false]];
        $this->deliver($this->text('Ada voucher?', 'wamid.V2'))->assertOk();
        $this->assertCount(1, $this->sentTexts());

        $this->claude->script = [['intent' => 'voucher', 'reply_text' => 'Pakai https://academy.pitcar.co.id/checkout/?kelas=kelas-online-ac&voucher=GRATIS100', 'handoff' => false]];
        $this->deliver($this->text('Ada voucher lain?', 'wamid.V3', now()->timestamp + 1, '628222222222'))->assertOk();
        $this->assertStringNotContainsString('GRATIS100', json_encode($this->sentTexts()), 'the invented code was not sent');
        $this->assertTrue(WaConversation::where('phone', '628222222222')->first()->isHandedOff());
    }

    public function test_conversation_memory_is_the_last_twenty_messages_as_alternating_turns(): void
    {
        $this->fakeKirimdev();
        Queue::fake();
        $this->deliver($this->text('pesan pertama', 'wamid.H0', now()->timestamp - 3000))->assertOk();
        $conversation = $this->conversation();

        for ($i = 1; $i <= 12; $i++) {
            $conversation->messages()->create(['direction' => 'out', 'sender' => 'ai', 'type' => 'text', 'body' => 'jawaban '.$i, 'status' => 'sent', 'sent_at' => now()->subSeconds(2900 - $i * 10), 'processed_at' => now()]);
            $conversation->messages()->create(['direction' => 'in', 'sender' => 'customer', 'type' => 'text', 'body' => 'tanya '.$i, 'provider_id' => 'wamid.HX'.$i, 'status' => 'received', 'sent_at' => now()->subSeconds(2895 - $i * 10), 'processed_at' => now()]);
        }

        $this->deliver($this->text('pertanyaan terakhir', 'wamid.HLAST'))->assertOk();
        app(Agent::class)->respond($conversation->id, WaMessage::where('provider_id', 'wamid.HLAST')->value('id'));

        $messages = $this->claude->calls[0]['messages'];
        $this->assertSame('user', $messages[0]['role']);
        $this->assertSame('user', end($messages)['role']);
        // The previous question was already answered; the new one joins the same customer turn.
        $this->assertStringEndsWith("\npertanyaan terakhir", end($messages)['content']);
        $this->assertLessThanOrEqual(20, array_sum(array_map(fn ($m) => substr_count($m['content'], "\n") + 1, $messages)));
        for ($i = 1; $i < count($messages); $i++) {
            $this->assertNotSame($messages[$i - 1]['role'], $messages[$i]['role']);
        }
        $this->assertStringNotContainsString('pesan pertama', json_encode($messages));
    }

    // ---- debounce --------------------------------------------------------

    public function test_a_burst_of_messages_is_answered_once_and_together(): void
    {
        $this->fakeKirimdev();
        Queue::fake();

        $this->deliver($this->text('Halo', 'wamid.B1'))->assertOk();
        $this->deliver($this->text('mau tanya kelas AC', 'wamid.B2'))->assertOk();
        $this->deliver($this->text('yang buat pemula ada?', 'wamid.B3'))->assertOk();
        Queue::assertPushed(ReplyToWhatsApp::class, 3);

        $ids = WaMessage::orderBy('id')->pluck('id');
        $agent = app(Agent::class);
        $conversationId = $this->conversation()->id;

        // The jobs for the first two messages find a newer one waiting and step aside.
        $agent->respond($conversationId, $ids[0]);
        $agent->respond($conversationId, $ids[1]);
        $this->assertCount(0, $this->claude->calls);
        $this->assertSame([], $this->sentTexts());

        $agent->respond($conversationId, $ids[2]);
        $this->assertCount(1, $this->claude->calls);
        $this->assertCount(1, $this->sentTexts());
        $last = end($this->claude->calls[0]['messages']);
        $this->assertSame("Halo\nmau tanya kelas AC\nyang buat pemula ada?", $last['content']);

        // And a late duplicate job finds nothing left to answer.
        $agent->respond($conversationId, $ids[2]);
        $this->assertCount(1, $this->claude->calls);
    }

    // ---- skip rules ------------------------------------------------------

    public function test_the_switch_off_means_no_ai_call_and_no_message_but_everything_is_stored(): void
    {
        $this->fakeKirimdev();
        Settings::put('enabled', false);

        $this->deliver($this->text('Halo', 'wamid.O1'))->assertOk();

        $this->assertCount(0, $this->claude->calls);
        $this->assertSame([], $this->sentTexts());
        $this->assertSame(1, WaMessage::count());
        $this->assertNotNull(WaMessage::first()->processed_at, 'seen, so it never resurfaces when the switch is turned on');
    }

    public function test_the_default_is_off(): void
    {
        AppSetting::where('key', 'like', 'wa_ai.%')->delete();

        $this->assertFalse(Settings::enabled());
    }

    public function test_a_chat_that_was_handed_off_stays_silent(): void
    {
        $this->fakeKirimdev();
        $this->deliver($this->text('Halo', 'wamid.HO1'))->assertOk();
        $this->conversation()->update(['handed_off_at' => now(), 'handoff_reason' => 'komplain']);
        $before = count($this->claude->calls);

        $this->deliver($this->text('Halo, ada orang?', 'wamid.HO2', now()->timestamp + 1))->assertOk();

        $this->assertCount($before, $this->claude->calls);
        $this->assertCount(1, $this->sentTexts(), 'only the first answer, nothing after the handoff');
    }

    public function test_a_chat_the_team_replied_in_recently_stays_silent_until_the_quiet_hours_pass(): void
    {
        $this->fakeKirimdev();
        $this->deliver($this->text('Halo', 'wamid.T1'))->assertOk();
        $this->claude->calls = [];
        Http::fake(['*' => Http::response(['data' => ['id' => 'msg_X', 'status' => 'queued']])]);
        $sent = $this->fixture('message_sent_dashboard');
        $sent['data']['timestamp'] = now()->toIso8601String();
        $this->deliver($sent, 'message.sent')->assertOk();

        $this->deliver($this->text('Terima kasih mbak', 'wamid.T2', now()->timestamp + 1))->assertOk();
        $this->assertCount(0, $this->claude->calls);

        $this->travel(7)->hours();
        $this->deliver($this->text('Mau tanya lagi', 'wamid.T3', now()->timestamp))->assertOk();
        $this->assertCount(1, $this->claude->calls);
    }

    public function test_a_paused_chat_stays_silent_and_can_be_resumed(): void
    {
        $this->fakeKirimdev();
        $this->deliver($this->text('Halo', 'wamid.PA1'))->assertOk();
        $this->claude->calls = [];
        $handoff = app(Handoff::class);

        $handoff->pause($this->conversation(), $this->admin());
        $this->assertSame('paused', $this->conversation()->status());
        $this->deliver($this->text('Halo?', 'wamid.PA2', now()->timestamp + 1))->assertOk();
        $this->assertCount(0, $this->claude->calls);

        $handoff->resume($this->conversation());
        $this->deliver($this->text('Halo??', 'wamid.PA3', now()->timestamp + 2))->assertOk();
        $this->assertCount(1, $this->claude->calls);
    }

    public function test_a_closed_24_hour_window_means_no_free_text(): void
    {
        $this->fakeKirimdev();

        $this->deliver($this->text('Halo', 'wamid.W1', now()->subHours(25)->timestamp))->assertOk();

        $this->assertCount(0, $this->claude->calls);
        $this->assertSame([], $this->sentTexts());
    }

    public function test_a_send_outside_the_window_is_marked_failed_without_calling_kirimdev(): void
    {
        $this->fakeKirimdev();
        $this->deliver($this->text('Halo', 'wamid.W2'))->assertOk();
        $conversation = $this->conversation();
        $conversation->update(['last_inbound_at' => now()->subHours(30)]);
        $row = app(Sender::class)->queue($conversation, 'Telat', WaMessage::AI);

        $this->assertFalse(app(Sender::class)->deliver($row));

        $this->assertSame('failed', $row->fresh()->status);
        $this->assertStringContainsString('24 jam', $row->fresh()->error);
    }

    // ---- media -----------------------------------------------------------

    public function test_a_voice_note_gets_one_polite_request_for_text_then_a_handoff(): void
    {
        $this->fakeKirimdev();
        $voice = fn (string $id) => tap($this->fixture('message_received_voice'), function (&$p) use ($id) {
            $m = &$p['entry'][0]['changes'][0]['value']['messages'][0];
            $m['id'] = $id;
            $m['timestamp'] = (string) now()->timestamp;
        });

        $this->deliver($voice('wamid.VN1'))->assertOk();

        $this->assertCount(0, $this->claude->calls);
        $this->assertCount(1, $this->sentTexts());
        $this->assertStringContainsString('ditulis', $this->sentTexts()[0]['text']['body']);
        $this->assertFalse($this->conversation()->isHandedOff());

        $this->deliver($voice('wamid.VN2'))->assertOk();

        $this->assertSame('media', $this->conversation()->handoff_reason);
        $this->assertCount(0, $this->claude->calls);
    }

    public function test_media_with_a_question_goes_to_the_ai_with_a_placeholder(): void
    {
        $this->fakeKirimdev();
        Queue::fake();
        $this->deliver($this->text('Ini kenapa ya?', 'wamid.MQ1'))->assertOk();
        $image = $this->fixture('message_received_image');
        $image['entry'][0]['changes'][0]['value']['messages'][0]['timestamp'] = (string) now()->timestamp;
        $this->deliver($image)->assertOk();

        app(Agent::class)->respond($this->conversation()->id, WaMessage::max('id'));

        $this->assertStringContainsString('[gambar] Bukti transfer', end($this->claude->calls[0]['messages'])['content']);
    }

    // ---- handoff ---------------------------------------------------------

    public function test_the_handoff_path_labels_the_contact_notifies_the_buyer_and_the_team_then_goes_quiet(): void
    {
        $this->fakeKirimdev();
        $admin = $this->admin();
        $this->claude->script = [['intent' => 'komplain', 'reply_text' => '', 'handoff' => true, 'handoff_reason' => 'komplain', 'summary' => 'Pelanggan merasa materi tidak sesuai.']];

        $this->deliver($this->text('Materinya kok beda sama yang dijanjikan', 'wamid.HF1'))->assertOk();

        $conversation = $this->conversation();
        $this->assertTrue($conversation->isHandedOff());
        $this->assertSame('komplain', $conversation->handoff_reason);
        $this->assertSame('Pelanggan merasa materi tidak sesuai.', $conversation->handoff_summary);
        $this->assertSame('handed_off', $conversation->status());
        $this->assertNotNull($conversation->handoff_label_at);

        // Exactly one message to the buyer: the configured notice, not the AI's own text.
        $sent = $this->sentTexts();
        $this->assertCount(1, $sent);
        $this->assertSame(Settings::DEFAULT_HANDOFF_MESSAGE, $sent[0]['text']['body']);
        $this->assertSame('system', WaMessage::where('direction', 'out')->first()->sender);

        // Label attached to the kirimdev contact, by id, after looking the label up by name.
        Http::assertSent(fn (Request $r) => $r->method() === 'GET' && str_contains($r->url(), '/v1/labels'));
        Http::assertSent(fn (Request $r) => $r->method() === 'POST'
            && str_ends_with($r->url(), '/106540352242922/contacts/ctc_01HXYZABCDEFGHJKMNPQRSTVWX/labels')
            && $r['label_id'] === 'lbl_01HXYZABCDEFGHJKMNPQRSTVWX');

        // The team's bell.
        $this->assertCount(1, $admin->fresh()->notifications);
        $this->assertSame('WhatsApp butuh CS', $admin->notifications->first()->data['title']);

        // And the AI is quiet from now on.
        $this->deliver($this->text('Halo??', 'wamid.HF2', now()->timestamp + 1))->assertOk();
        $this->assertCount(1, $this->claude->calls);
        $this->assertCount(1, $this->sentTexts());
    }

    public function test_the_handoff_label_name_message_and_hours_note_are_configurable(): void
    {
        $this->fakeKirimdev();
        Settings::put('handoff_label', 'urgent-cs');
        Settings::put('handoff_message', 'Sebentar ya kak, tim kami segera datang.');
        Settings::put('business_hours_note', 'Jam kerja 08.00 sampai 17.00 WIB.');
        $this->claude->script = [['intent' => 'minta_cs', 'reply_text' => '', 'handoff' => true, 'handoff_reason' => 'minta_cs']];

        $this->deliver($this->text('Boleh tanya soal kerja sama sponsor?', 'wamid.HC1'))->assertOk();

        $this->assertSame('Sebentar ya kak, tim kami segera datang. Jam kerja 08.00 sampai 17.00 WIB.', $this->sentTexts()[0]['text']['body']);
        // "urgent-cs" does not exist in the faked label list, so it is created.
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/v1/labels') && $r['name'] === 'urgent-cs');
    }

    public function test_a_label_that_fails_does_not_undo_the_handoff(): void
    {
        Http::fake([
            'api.kirimdev.com/v1/*/messages' => Http::response(['data' => ['id' => 'msg_1', 'status' => 'queued']]),
            '*' => Http::response(['error' => ['code' => 'internal_error', 'message' => 'boom']], 500),
        ]);
        $this->claude->script = [['intent' => 'komplain', 'reply_text' => '', 'handoff' => true, 'handoff_reason' => 'komplain']];

        $this->deliver($this->text('Saya mau komplain soal materi', 'wamid.LF1'))->assertOk();

        $conversation = $this->conversation();
        $this->assertTrue($conversation->isHandedOff());
        $this->assertNull($conversation->handoff_label_at);
        $this->assertCount(1, $this->sentTexts());
    }

    public function test_words_that_always_mean_a_person_hand_off_without_asking_the_ai(): void
    {
        $this->fakeKirimdev();

        $this->deliver($this->text('Saya mau refund', 'wamid.TR1'))->assertOk();

        $this->assertCount(0, $this->claude->calls);
        $this->assertSame('refund', $this->conversation()->handoff_reason);
        $this->assertCount(1, $this->sentTexts());
    }

    public function test_an_ai_answer_that_makes_no_sense_becomes_a_handoff(): void
    {
        $this->fakeKirimdev();
        $this->claude->script = [null];

        $this->deliver($this->text('Halo', 'wamid.NS1'))->assertOk();
        $this->assertSame('tidak_yakin', $this->conversation()->handoff_reason);

        $this->claude->script = [['intent' => 'sapaan', 'reply_text' => '   ', 'handoff' => false]];
        $this->deliver($this->text('Halo', 'wamid.NS2', now()->timestamp, '628333333333'))->assertOk();
        $this->assertSame('tidak_yakin', WaConversation::where('phone', '628333333333')->first()->handoff_reason);
    }

    public function test_releasing_a_chat_returns_it_to_the_ai_and_removes_the_label(): void
    {
        $this->fakeKirimdev();
        $this->claude->script = [['intent' => 'komplain', 'reply_text' => '', 'handoff' => true, 'handoff_reason' => 'komplain']];
        $this->deliver($this->text('Materinya tidak sesuai', 'wamid.RL1'))->assertOk();
        $this->claude->script = [['intent' => 'sapaan', 'reply_text' => 'Halo kak, ada yang bisa dibantu?', 'handoff' => false]];
        $this->claude->calls = [];

        app(Handoff::class)->release($this->conversation(), $this->admin());

        $conversation = $this->conversation();
        $this->assertFalse($conversation->isHandedOff());
        $this->assertNull($conversation->handoff_label_at);
        $this->assertSame('ai', $conversation->status());
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/contacts/ctc_01HXYZABCDEFGHJKMNPQRSTVWX/labels/lbl_01HXYZABCDEFGHJKMNPQRSTVWX'));

        $this->deliver($this->text('Halo lagi', 'wamid.RL2', now()->timestamp + 1))->assertOk();
        $this->assertCount(1, $this->claude->calls);
    }

    // ---- cost guards -----------------------------------------------------

    public function test_the_daily_cap_hands_new_chats_to_the_team_instead_of_calling_the_ai(): void
    {
        $this->fakeKirimdev();
        Settings::put('max_replies_per_day', 2);
        Settings::put('max_replies_per_number_per_hour', 0);

        foreach (['628111111111', '628222222222'] as $i => $phone) {
            $this->deliver($this->text('Halo', 'wamid.C'.$i, now()->timestamp, $phone))->assertOk();
        }
        $this->assertCount(2, $this->claude->calls);

        $this->deliver($this->text('Halo', 'wamid.C9', now()->timestamp, '628333333333'))->assertOk();

        $this->assertCount(2, $this->claude->calls, 'no third AI call');
        $this->assertSame('batas_ai', WaConversation::where('phone', '628333333333')->first()->handoff_reason);
    }

    public function test_the_per_number_rate_limit_stops_a_chatty_number(): void
    {
        $this->fakeKirimdev();
        Settings::put('max_replies_per_number_per_hour', 2);

        foreach (range(1, 3) as $i) {
            $this->deliver($this->text('Pertanyaan '.$i, 'wamid.RT'.$i, now()->timestamp + $i))->assertOk();
        }

        $this->assertCount(2, $this->claude->calls);
        $this->assertSame('batas_ai', $this->conversation()->handoff_reason);
    }

    public function test_without_an_anthropic_key_the_chat_goes_to_the_team(): void
    {
        $this->fakeKirimdev();
        $this->claude->on = false;

        $this->deliver($this->text('Halo', 'wamid.NK1'))->assertOk();

        $this->assertSame('ai_error', $this->conversation()->handoff_reason);
        $this->assertCount(0, $this->claude->calls);
    }

    // ---- failures and retries --------------------------------------------

    public function test_a_kirimdev_outage_keeps_the_written_reply_and_the_retry_sends_it_once(): void
    {
        Queue::fake();
        $this->deliver($this->text('Halo', 'wamid.RE1'))->assertOk();
        $conversation = $this->conversation();
        $id = WaMessage::value('id');

        $this->fakeKirimdev();
        $this->sendResponse = fn () => Http::response(['error' => ['code' => 'internal_error', 'message' => 'down']], 503);
        try {
            app(Agent::class)->respond($conversation->id, $id);
            $this->fail('A temporary kirimdev failure must make the job retry.');
        } catch (SendFailedTemporarily) {
        }

        $this->assertCount(1, $this->claude->calls);
        $reply = WaMessage::where('direction', 'out')->firstOrFail();
        $this->assertSame('queued', $reply->status);
        $this->assertNotNull(WaMessage::find($id)->processed_at, 'the question is answered; only the sending is outstanding');

        $this->sendResponse = null;
        app(Agent::class)->respond($conversation->id, $id);

        $this->assertCount(1, $this->claude->calls, 'the retry does not ask the AI again');
        // Two attempts at the same stored reply, under the same idempotency key, so kirimdev cannot deliver it twice.
        $attempts = collect(Http::recorded())->filter(fn ($pair) => str_ends_with($pair[0]->url(), '/messages'));
        $this->assertCount(2, $attempts);
        $this->assertSame($attempts[0][0]->header('Idempotency-Key'), $attempts[1][0]->header('Idempotency-Key'));
        $this->assertSame('sent', $reply->fresh()->status);
        $this->assertSame(1, WaMessage::where('direction', 'out')->count());
    }

    public function test_when_the_ai_api_keeps_failing_the_job_hands_the_chat_to_the_team(): void
    {
        Queue::fake();
        $this->fakeKirimdev();
        $this->claude->fail = true;
        $this->deliver($this->text('Halo', 'wamid.AF1'))->assertOk();
        $conversation = $this->conversation();
        $id = WaMessage::value('id');

        try {
            app(Agent::class)->respond($conversation->id, $id);
            $this->fail('An AI failure must make the job retry.');
        } catch (\RuntimeException) {
        }
        $this->assertNull(WaMessage::find($id)->processed_at, 'still pending, so a retry answers it');
        $this->assertFalse($conversation->fresh()->isHandedOff());

        (new ReplyToWhatsApp($conversation->id, $id))->failed(new \RuntimeException('overloaded'));

        $this->assertSame('ai_error', $conversation->fresh()->handoff_reason);
        $this->assertCount(1, $this->sentTexts());
    }

    public function test_kirimdev_refusing_a_send_outright_is_recorded_and_not_retried(): void
    {
        $this->fakeKirimdev();
        $this->sendResponse = fn () => Http::response(['error' => ['code' => 'outside_24h_window', 'message' => 'closed']], 422);

        $this->deliver($this->text('Halo', 'wamid.RF1'))->assertOk();

        $this->assertSame('failed', WaMessage::where('direction', 'out')->first()->status);
        $this->assertStringContainsString('outside_24h_window', WaMessage::where('direction', 'out')->first()->error);
    }
}
