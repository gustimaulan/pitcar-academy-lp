<?php

namespace Tests\Feature\CsBot;

use App\CsBot\Brain\Catalog;
use App\CsBot\Brain\Claude;
use App\CsBot\Brain\Prompt;
use App\CsBot\Brain\ReplyGuard;
use App\CsBot\Models\Branch;
use App\CsBot\Models\Handoff;
use App\CsBot\Models\Inbound;
use App\CsBot\Models\Reply;
use App\CsBot\Responder;
use App\CsBot\Settings;
use App\CsBot\Tebar\TebarError;
use App\Models\AppSetting;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

class DeskApiTest extends CsBotTestCase
{
    private const TOKEN = 'desk-token-for-tests';

    protected function setUp(): void
    {
        parent::setUp();
        config(['csbot.desk.token' => self::TOKEN]);
    }

    private function api(string $method, string $path, array $data = []): TestResponse
    {
        return $this->withToken(self::TOKEN)->json($method, '/api/csbot/v1/'.$path, $data);
    }

    private function handedOff(string $text = 'Servis rem berapa kak?', string $reason = 'harga_booking', ?Inbound $inbound = null): Inbound
    {
        $inbound ??= $this->comment($text);
        $inbound->close(Inbound::HANDED_OFF);
        Handoff::create(['inbound_id' => $inbound->id, 'branch_id' => $inbound->branch_id, 'reason' => $reason]);

        return $inbound;
    }

    public function test_the_api_is_off_without_a_token_and_closed_to_a_wrong_one(): void
    {
        $this->json('GET', '/api/csbot/v1/branches', ['scope' => '*'])->assertStatus(401);
        $this->withToken('wrong')->json('GET', '/api/csbot/v1/branches', ['scope' => '*'])->assertStatus(401);

        config(['csbot.desk.token' => '']);
        $this->withToken('')->json('GET', '/api/csbot/v1/branches', ['scope' => '*'])->assertStatus(503);
    }

    public function test_a_caller_sees_only_the_branches_in_its_scope(): void
    {
        $tegal = Branch::create(['name' => 'Pitcar Tegal', 'slug' => 'tegal', 'tebar_profile_id' => 'tegal']);
        $mine = $this->handedOff();
        $theirs = $this->handedOff('Alamat Tegal?', 'tidak_yakin', $this->comment('Alamat Tegal?', ['branch_id' => $tegal->id]));

        $this->api('GET', 'inbound', ['scope' => 'purbalingga'])->assertOk()
            ->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.id', $mine->id)->assertJsonPath('counts.perlu', 1);
        $this->api('GET', 'inbound', ['scope' => '*'])->assertJsonCount(2, 'rows')->assertJsonPath('counts.perlu', 2);
        $this->api('GET', 'inbound')->assertOk()->assertJsonCount(0, 'rows');

        $this->api('GET', 'inbound/'.$theirs->id, ['scope' => 'purbalingga'])->assertStatus(404);
        $this->api('POST', 'inbound/'.$theirs->id.'/reply', ['scope' => 'purbalingga', 'text' => 'Halo', 'actor' => 'Rina'])->assertStatus(404);
        $this->assertSame([], $this->tebar->calls);

        $this->api('GET', 'branches', ['scope' => 'purbalingga'])->assertJsonCount(1, 'branches')->assertJsonPath('branches.0.open', 1);
        $this->api('PATCH', 'branches/tegal', ['scope' => 'purbalingga', 'mode' => 'live'])->assertStatus(404);
    }

    public function test_tabs_search_and_paging(): void
    {
        $open = $this->handedOff('Booking besok bisa?');
        $done = $this->handedOff('Sudah beres');
        $done->handoff->update(['resolved_at' => now()]);
        $failed = $this->comment('Gagal terkirim');
        $failed->close(Inbound::FAILED, 'gagal_kirim');
        $draft = $this->comment('Buka jam berapa?');
        $draft->close(Inbound::DRAFTED);

        $ids = fn (array $query) => collect($this->api('GET', 'inbound', ['scope' => '*'] + $query)->json('rows'))->pluck('id')->all();

        $this->assertSame([$failed->id, $open->id], $ids([]));
        $this->assertSame([$draft->id], $ids(['tab' => 'draf']));
        $this->assertSame([$draft->id, $failed->id, $done->id, $open->id], $ids(['tab' => 'semua']));
        $this->assertSame([$open->id], $ids(['tab' => 'semua', 'q' => 'booking']));

        $page = $this->api('GET', 'inbound', ['scope' => '*', 'tab' => 'semua', 'limit' => 2]);
        $page->assertJsonCount(2, 'rows')->assertJsonPath('next', $failed->id);
        $this->assertSame([$done->id, $open->id], $ids(['tab' => 'semua', 'limit' => 2, 'before' => $failed->id]));
    }

    public function test_a_person_answers_a_comment_and_the_handoff_closes(): void
    {
        $inbound = $this->handedOff();

        $this->api('POST', 'inbound/'.$inbound->id.'/reply', ['scope' => 'purbalingga', 'text' => '  Servis rem mulai Rp250.000 kak  ', 'actor' => 'Rina (Purbalingga)'])
            ->assertOk()->assertJsonPath('status', Inbound::REPLIED)->assertJsonPath('last.action', Reply::MANUAL)
            ->assertJsonPath('last.sent_by', 'Rina (Purbalingga)')->assertJsonPath('handoff.resolved_by', 'Rina (Purbalingga)');

        $this->assertSame(['replyToComment', $inbound->tebar_id, 'Servis rem mulai Rp250.000 kak'], $this->tebar->calls[0]);
        $this->assertSame(self::PROFILE, $this->tebar->profile);
        $this->assertNotNull($inbound->handoff->refresh()->resolved_at);
        $this->api('GET', 'inbound', ['scope' => '*'])->assertJsonPath('counts.perlu', 0);
    }

    public function test_a_dm_is_answered_in_its_conversation_and_read_live(): void
    {
        $inbound = $this->dm('Bisa home service?');

        $this->api('GET', 'inbound/'.$inbound->id, ['scope' => '*'])->assertOk()
            ->assertJsonPath('thread.window_open', true)->assertJsonPath('thread.messages.0.from', 'customer');

        $this->api('POST', 'inbound/'.$inbound->id.'/reply', ['scope' => '*', 'text' => 'Bisa kak', 'actor' => 'Rina'])->assertOk();
        $this->assertSame(['sendDm', $inbound->conversation_id, 'Bisa kak'], $this->tebar->calls[0]);
    }

    public function test_a_reply_is_refused_when_empty_too_long_repeated_or_while_the_bot_works(): void
    {
        $tiktok = $this->handedOff('Halo', 'tidak_yakin', $this->comment('Halo', ['platform' => 'tiktok']));

        $this->api('POST', 'inbound/'.$tiktok->id.'/reply', ['scope' => '*', 'text' => '   ', 'actor' => 'Rina'])->assertStatus(422);
        $this->api('POST', 'inbound/'.$tiktok->id.'/reply', ['scope' => '*', 'text' => str_repeat('a', 151), 'actor' => 'Rina'])
            ->assertStatus(422)->assertJsonPath('message', 'Balasan terlalu panjang: 151 dari paling banyak 150 karakter.');
        $this->assertSame([], $this->tebar->calls);

        $send = ['scope' => '*', 'text' => 'Siap kak', 'actor' => 'Rina', 'request_id' => 'r-1'];
        $this->api('POST', 'inbound/'.$tiktok->id.'/reply', $send)->assertOk();
        $this->api('POST', 'inbound/'.$tiktok->id.'/reply', $send)->assertStatus(409)->assertJsonPath('reason', 'duplicate');
        $this->assertCount(1, array_filter($this->tebar->calls, fn ($c) => $c[0] === 'replyToComment'));

        $busy = $this->handedOff('Lagi diproses');
        $lock = cache()->lock('csbot:inbound:'.$busy->id, 60);
        $lock->get();
        $this->api('POST', 'inbound/'.$busy->id.'/reply', ['scope' => '*', 'text' => 'Halo', 'actor' => 'Rina'])->assertStatus(409)->assertJsonPath('reason', 'busy');
        $lock->release();
    }

    public function test_a_send_tebar_refuses_is_reported_and_leaves_the_message_open(): void
    {
        $inbound = $this->handedOff();
        $this->tebar->failNextSend = new TebarError('Tebar menolak reply_to_comment: object_not_found: Unsupported post request.');

        $this->api('POST', 'inbound/'.$inbound->id.'/reply', ['scope' => '*', 'text' => 'Halo kak', 'actor' => 'Rina'])
            ->assertStatus(503)->assertJsonPath('reason', 'send_failed')
            ->assertJsonPath('message', 'Balasan tidak terkirim. Komentarnya sudah tidak ada di Instagram (dihapus atau disembunyikan).');

        $this->assertSame(Inbound::HANDED_OFF, $inbound->refresh()->status);
        $this->assertNull($inbound->handoff->resolved_at);
        $this->assertSame(0, $inbound->replies()->count());
    }

    public function test_marking_done_closes_the_handoff_without_sending(): void
    {
        $inbound = $this->handedOff();

        $this->api('POST', 'inbound/'.$inbound->id.'/resolve', ['scope' => '*', 'actor' => 'Rina'])->assertOk()->assertJsonPath('handoff.resolved_by', 'Rina');
        $this->assertSame([], $this->tebar->calls);

        $plain = $this->comment('Tanpa operan');
        $this->api('POST', 'inbound/'.$plain->id.'/resolve', ['scope' => '*', 'actor' => 'Rina'])->assertStatus(422);
    }

    public function test_a_reply_the_platform_refused_can_be_closed_without_sending(): void
    {
        $failed = $this->comment('Lokasinya di mana?');
        $failed->close(Inbound::FAILED, 'gagal_kirim');
        $answered = $this->comment('Terima kasih');
        $answered->close(Inbound::REPLIED);

        $this->api('POST', 'inbound/'.$failed->id.'/resolve', ['scope' => '*', 'actor' => 'Rina'])
            ->assertOk()->assertJsonPath('status', Inbound::SKIPPED)->assertJsonPath('skip_reason', 'ditutup_cs');
        $this->api('GET', 'inbound', ['scope' => '*'])->assertJsonPath('counts.perlu', 0);
        $this->api('POST', 'inbound/'.$answered->id.'/resolve', ['scope' => '*', 'actor' => 'Rina'])->assertStatus(422);
        $this->assertSame([], $this->tebar->calls);
    }

    public function test_a_person_s_replies_do_not_use_up_the_bot_s_hourly_share(): void
    {
        config(['csbot.max_replies_per_account_per_hour' => 1]);
        $this->live();
        $first = $this->handedOff();
        $this->api('POST', 'inbound/'.$first->id.'/reply', ['scope' => '*', 'text' => 'Siap kak', 'actor' => 'Rina'])->assertOk();

        $next = $this->comment('Buka jam berapa kak?');
        app(Responder::class)->handle($next);

        $this->assertSame(Inbound::REPLIED, $next->refresh()->status);
    }

    public function test_published_items_from_sokasistem_become_facts_only_while_in_force(): void
    {
        $this->travelTo(now('Asia/Jakarta')->setDate(2026, 12, 19)->setTime(10, 0));
        $this->branch->update(['knowledge' => 'Alamat: Jl. Contoh No. 1']);

        $this->api('PUT', 'branches/purbalingga/knowledge', ['scope' => 'purbalingga', 'items' => [
            ['kind' => 'promo', 'name' => 'Ganti oli hemat', 'content' => 'Gratis cek 32 titik.', 'price' => 'Rp199.000', 'start' => '2026-12-01', 'end' => '2026-12-31'],
            ['kind' => 'promo', 'name' => 'Promo November', 'content' => 'Diskon AC.', 'price' => 'Rp99.000', 'start' => '2026-11-01', 'end' => '2026-11-30'],
            ['kind' => 'promo', 'name' => 'Promo Januari', 'content' => 'Tune up.', 'price' => 'Rp150.000', 'start' => '2027-01-01', 'end' => null],
            ['kind' => 'knowledge', 'name' => 'Apakah bisa home service?', 'content' => 'Bisa, mekanik datang ke rumah.', 'price' => null, 'start' => null, 'end' => null],
        ]])->assertOk()->assertJsonPath('shared_items', 4)->assertJsonPath('has_facts', true);

        $facts = $this->branch->refresh()->facts();
        $this->assertStringContainsString("Promo: Ganti oli hemat\nGratis cek 32 titik.\nHarga: Rp199.000\nBerlaku: mulai 2026-12-01 sampai 2026-12-31", $facts);
        $this->assertStringContainsString("Apakah bisa home service?\nBisa, mekanik datang ke rumah.", $facts);
        $this->assertStringContainsString('Alamat: Jl. Contoh No. 1', $facts);
        $this->assertStringNotContainsString('November', $facts);
        $this->assertStringNotContainsString('Januari', $facts);

        $this->assertStringContainsString('Ganti oli hemat', (new Prompt)->system($this->branch)[1]['text']);
        $guard = new ReplyGuard;
        $this->assertNotNull($guard->clean('Ada kak, ganti oli Rp199.000 sampai akhir bulan', 'comment', $this->branch));
        $this->assertNull($guard->clean('Diskon AC Rp99.000 kak', 'comment', $this->branch));

        $this->travelTo(now('Asia/Jakarta')->setDate(2027, 1, 2)->setTime(10, 0));
        $this->assertStringNotContainsString('Ganti oli hemat', $this->branch->facts());
        $this->assertStringContainsString('Promo Januari', $this->branch->facts());

        $this->api('PUT', 'branches/purbalingga/knowledge', ['scope' => 'purbalingga', 'items' => []])->assertOk()->assertJsonPath('shared_items', 0);
        $this->api('PUT', 'branches/purbalingga/knowledge', ['scope' => 'purbalingga', 'items' => [['kind' => 'iklan', 'name' => 'x', 'content' => 'y']]])->assertStatus(422);
    }

    public function test_the_switch_and_a_branch_s_mode_are_set_from_the_desk(): void
    {
        $this->api('PATCH', 'settings', ['enabled' => false])->assertOk()->assertJsonPath('enabled', false);
        $this->assertFalse(Settings::enabled());

        $this->api('PATCH', 'branches/purbalingga', ['scope' => '*', 'mode' => 'live', 'is_active' => false])
            ->assertOk()->assertJsonPath('mode', 'live')->assertJsonPath('is_active', false);
        $this->api('PATCH', 'branches/purbalingga', ['scope' => '*', 'mode' => 'otomatis'])->assertStatus(422);
        $this->assertSame('live', $this->branch->refresh()->mode);
    }

    public function test_the_style_and_a_branch_s_knowledge_are_edited_from_the_desk(): void
    {
        $this->api('GET', 'settings')->assertOk()->assertJsonPath('style_is_default', true);
        $this->api('PATCH', 'settings', ['style' => 'Kamu Mincar. Ikut bercanda kalau diajak bercanda.'])
            ->assertOk()->assertJsonPath('style_is_default', false)->assertJsonPath('enabled', true);
        $this->assertSame('Kamu Mincar. Ikut bercanda kalau diajak bercanda.', Settings::style());
        $this->api('PATCH', 'settings', ['style' => ''])->assertOk()->assertJsonPath('style_is_default', true);

        $this->api('PATCH', 'branches/purbalingga', ['scope' => 'purbalingga', 'knowledge' => 'Alamat: Jl. Baru No. 2', 'cs_whatsapp' => '6281200000002'])
            ->assertOk()->assertJsonPath('knowledge', 'Alamat: Jl. Baru No. 2')->assertJsonPath('cs_whatsapp', '6281200000002');
        $this->api('PATCH', 'branches/purbalingga', ['scope' => 'tegal', 'knowledge' => 'x'])->assertNotFound();
        $this->api('PATCH', 'branches/purbalingga', ['scope' => '*', 'cs_whatsapp' => 'wa.me/abc'])->assertStatus(422);
        $this->assertSame('Alamat: Jl. Baru No. 2', $this->branch->refresh()->knowledge);
    }

    public function test_rough_notes_become_a_knowledge_draft_that_is_not_saved(): void
    {
        $this->branch->update(['knowledge' => 'Alamat: Jl. Lama No. 1']);
        $this->claude->drafts['tulis_knowledge'] = ['knowledge' => " Alamat:\nJl. Lama No. 1\n\nJam buka:\nSetiap hari 08.00 sampai 17.00 ", 'catatan' => 'Nomor WA belum ada.'];

        $this->api('POST', 'branches/purbalingga/knowledge/draft', ['scope' => 'purbalingga', 'notes' => 'buka tiap hari jam 8 sampai 5', 'current' => 'Alamat: Jl. Lama No. 1'])
            ->assertOk()->assertJsonPath('knowledge', "Alamat:\nJl. Lama No. 1\n\nJam buka:\nSetiap hari 08.00 sampai 17.00")->assertJsonPath('note', 'Nomor WA belum ada.');

        $call = end($this->claude->calls);
        $this->assertSame(config('csbot.models.draft'), $call['model']);
        $this->assertStringContainsString($this->branch->name, $call['system'][0]['text']);
        $this->assertStringContainsString('buka tiap hari jam 8 sampai 5', $call['messages'][0]['content']);
        $this->assertStringContainsString('Jl. Lama No. 1', $call['messages'][0]['content']);
        $this->assertSame('Alamat: Jl. Lama No. 1', $this->branch->refresh()->knowledge);

        $this->api('POST', 'branches/purbalingga/knowledge/draft', ['scope' => 'tegal', 'notes' => 'x'])->assertNotFound();
        $this->api('POST', 'branches/purbalingga/knowledge/draft', ['scope' => '*'])->assertStatus(422);
    }

    public function test_pasted_promo_text_becomes_items_and_bad_rows_are_dropped(): void
    {
        $this->claude->drafts['daftar_butir'] = ['catatan' => '', 'items' => [
            ['kind' => 'promo', 'name' => ' Tune Up Gurah ', 'content' => 'Tune up dan gurah mesin.', 'price' => 'Rp 149.000', 'start' => '2026-12-01', 'end' => '2026-12-31'],
            ['kind' => 'promo', 'name' => 'Ganti Oli', 'content' => 'Gratis cek 20 titik.', 'price' => '', 'start' => 'Desember', 'end' => null],
            ['kind' => 'knowledge', 'name' => 'Bisa bayar pakai QRIS?', 'content' => 'Bisa.', 'price' => 'Rp 1', 'start' => '2026-12-01', 'end' => null],
            ['kind' => 'promo', 'name' => '', 'content' => 'tanpa nama', 'price' => null, 'start' => null, 'end' => null],
            'bukan baris',
        ]];

        $items = $this->api('POST', 'drafts/items', ['text' => 'PROMO DESEMBER Tune Up Gurah 149rb', 'today' => '2026-12-19', 'branch' => 'Pitcar Tegal'])
            ->assertOk()->assertJsonCount(3, 'items')->json('items');

        $this->assertSame(['kind' => 'promo', 'name' => 'Tune Up Gurah', 'content' => 'Tune up dan gurah mesin.', 'price' => 'Rp 149.000', 'start' => '2026-12-01', 'end' => '2026-12-31'], $items[0]);
        $this->assertSame([null, null, null], [$items[1]['price'], $items[1]['start'], $items[1]['end']]);
        $this->assertSame(['knowledge', null, null], [$items[2]['kind'], $items[2]['price'], $items[2]['start']]);

        $call = end($this->claude->calls);
        $this->assertStringContainsString('cabang Pitcar Tegal', $call['system'][0]['text']);
        $this->assertStringContainsString('2026-12-19', $call['system'][0]['text']);
        $this->assertSame(['promo', 'knowledge'], $call['tool']['inputSchema']['properties']['items']['items']['properties']['kind']['enum']);

        $this->api('POST', 'drafts/items', ['text' => 'x', 'kind' => 'promo'])->assertOk()->assertJsonCount(2, 'items');
        $this->api('POST', 'drafts/items', ['text' => ''])->assertStatus(422);
    }

    public function test_a_draft_says_why_when_the_model_is_off_down_or_refuses(): void
    {
        $this->claude->refuse = true;
        $this->api('POST', 'drafts/items', ['text' => 'promo'])->assertStatus(422)->assertJsonPath('reason', 'invalid');

        $this->claude->refuse = false;
        $this->claude->fail = true;
        $this->api('POST', 'drafts/items', ['text' => 'promo'])->assertStatus(503)->assertJsonPath('reason', 'ai_down');

        $this->claude->on = false;
        $this->api('POST', 'branches/purbalingga/knowledge/draft', ['scope' => '*', 'notes' => 'x'])->assertStatus(503)->assertJsonPath('reason', 'ai_off');
    }

    // ---- models, the try-out, and the content around a message ---------------

    public function test_models_and_the_confidence_floor_are_read_and_changed(): void
    {
        $this->api('GET', 'settings')->assertOk()
            ->assertJsonPath('models.triage', 'claude-haiku-5-5')->assertJsonPath('models.technical', 'claude-sonnet-5-5')
            ->assertJsonPath('min_confidence', 0.7)
            ->assertJsonPath('model_options', ['claude-haiku-5-5', 'claude-sonnet-5-5', 'claude-opus-5-5']);

        $this->api('PATCH', 'settings', ['models' => ['answer' => 'claude-sonnet-5-5'], 'min_confidence' => 0.8])->assertOk()
            ->assertJsonPath('models.answer', 'claude-sonnet-5-5')->assertJsonPath('models.triage', 'claude-haiku-5-5')
            ->assertJsonPath('min_confidence', 0.8);

        $this->api('PATCH', 'settings', ['models' => ['answer' => 'gpt-entah']])->assertStatus(422);
        $this->api('PATCH', 'settings', ['min_confidence' => 0.2])->assertStatus(422);
        $this->assertSame('claude-sonnet-5-5', Settings::model('answer'));
    }

    public function test_the_ai_key_is_checked_with_anthropic_saved_encrypted_and_never_sent_back(): void
    {
        config(['csbot.anthropic.key' => 'sk-ant-env-key-lama-0000']);
        $this->api('GET', 'settings')->assertOk()
            ->assertJsonPath('ai_key.source', 'env')->assertJsonPath('ai_key.tail', '0000');

        Http::fake(fn ($r) => str_contains($r->header('x-api-key')[0] ?? '', 'ditolak')
            ? Http::response(['error' => ['type' => 'authentication_error']], 401)
            : Http::response(['data' => []], 200));
        $this->api('PUT', 'settings/ai-key', ['key' => 'sk-ant-ditolak-1234567890', 'actor' => 'Rina (Pitcar Group)'])
            ->assertStatus(422)->assertJsonPath('reason', 'key_rejected');
        $this->api('PUT', 'settings/ai-key', ['key' => 'bukan kunci', 'actor' => 'Rina'])->assertStatus(422);
        $this->assertSame('sk-ant-env-key-lama-0000', Settings::anthropicKey());

        $res = $this->api('PUT', 'settings/ai-key', ['key' => 'sk-ant-kunci-baru-abcd9876', 'actor' => 'Rina (Pitcar Group)'])->assertOk()
            ->assertJsonPath('ai_key.source', 'panel')->assertJsonPath('ai_key.tail', '9876')->assertJsonPath('ai_key.by', 'Rina (Pitcar Group)');
        $this->assertStringNotContainsString('sk-ant-kunci-baru', $res->getContent());
        $this->assertSame('sk-ant-kunci-baru-abcd9876', Settings::anthropicKey());
        $this->assertStringNotContainsString('sk-ant-kunci-baru', (string) AppSetting::get('csbot.anthropic_key'));
        Http::assertSent(fn ($r) => $r->hasHeader('x-api-key', 'sk-ant-kunci-baru-abcd9876') && str_contains($r->url(), '/v1/models'));

        $this->api('PUT', 'settings/ai-key', ['key' => '', 'actor' => 'Rina'])->assertOk()->assertJsonPath('ai_key.source', 'env');
        $this->assertSame('sk-ant-env-key-lama-0000', Settings::anthropicKey());
    }

    public function test_the_bot_uses_the_saved_key_over_the_env_key(): void
    {
        config(['csbot.anthropic.key' => null]);
        $this->assertFalse((new Claude)->configured());

        Settings::putAnthropicKey('sk-ant-dari-sokasistem-1111', 'Rina');
        $this->assertTrue((new Claude)->configured());
    }

    public function test_a_try_out_shows_what_the_bot_would_do_and_stores_and_sends_nothing(): void
    {
        $this->live();
        $this->claude->triage = ['kategori' => 'info', 'ditujukan_ke' => 'pitcar', 'nada' => 'serius', 'sembunyikan' => false, 'balasan_oper' => '', 'alasan' => 'tanya jam buka'];

        $this->api('POST', 'test', ['scope' => '*', 'branch' => 'purbalingga', 'kind' => 'comment', 'text' => 'Buka jam berapa?', 'post_text' => 'Promo akhir tahun', 'style' => 'Gaya percobaan.'])
            ->assertOk()->assertJsonPath('action', Reply::BALAS)->assertJsonPath('category', 'info')->assertJsonPath('target', 'pitcar')
            ->assertJsonPath('model', 'claude-haiku-5-5')->assertJsonPath('branch.mode', 'live')
            ->assertJsonPath('text', 'Siap kak, Pitcar Purbalingga buka Senin sampai Sabtu ya 🙏');

        $this->assertSame('Gaya percobaan.', $this->claude->calls[0]['system'][0]['text']);
        $this->assertStringContainsString('Promo akhir tahun', $this->claude->calls[0]['messages'][0]['content']);
        $this->assertSame(0, Inbound::count());
        $this->assertSame(0, Reply::count());
        $this->assertSame([], $this->tebar->calls);
    }

    public function test_a_try_out_of_a_dm_carries_the_turns_before_it(): void
    {
        $this->api('POST', 'test', ['scope' => 'purbalingga', 'branch' => 'purbalingga', 'kind' => 'dm', 'text' => 'Kalau Sabtu?', 'history' => [
            ['from' => 'customer', 'text' => 'Buka jam berapa?'], ['from' => 'us', 'text' => 'Senin sampai Sabtu kak'],
        ]])->assertOk();

        $prompt = $this->claude->calls[0]['messages'][0]['content'];
        $this->assertStringContainsString("[pelanggan] Buka jam berapa?\n[Pitcar] Senin sampai Sabtu kak", $prompt);
    }

    public function test_a_stored_message_is_tried_again_without_touching_it(): void
    {
        $inbound = $this->handedOff('pkl pull ganti oli');
        $this->claude->triage = ['kategori' => 'ringan', 'ditujukan_ke' => 'konten', 'nada' => 'bercanda', 'sembunyikan' => false, 'balasan_oper' => '', 'alasan' => 'menyahut video'];

        $this->api('POST', 'test', ['scope' => 'purbalingga', 'inbound_id' => $inbound->id])->assertOk()
            ->assertJsonPath('action', Reply::BALAS)->assertJsonPath('message', 'pkl pull ganti oli')->assertJsonPath('tone', 'bercanda');

        $this->assertSame(Inbound::HANDED_OFF, $inbound->refresh()->status);
        $this->assertSame(0, $inbound->replies()->count());
    }

    public function test_a_try_out_stays_inside_the_callers_branches_and_needs_the_ai(): void
    {
        Branch::create(['name' => 'Pitcar Tegal', 'slug' => 'tegal', 'tebar_profile_id' => 'ws-tegal', 'is_active' => true]);

        $this->api('POST', 'test', ['scope' => 'purbalingga', 'branch' => 'tegal', 'text' => 'Halo'])->assertStatus(404);
        $this->api('POST', 'test', ['scope' => 'purbalingga', 'branch' => 'purbalingga'])->assertStatus(422);

        $this->claude->on = false;
        $this->api('POST', 'test', ['scope' => '*', 'branch' => 'purbalingga', 'text' => 'Halo'])->assertStatus(503)->assertJsonPath('reason', 'ai_off');

        $this->claude->on = true;
        $this->claude->fail = true;
        $this->api('POST', 'test', ['scope' => '*', 'branch' => 'purbalingga', 'text' => 'Halo'])->assertStatus(503)->assertJsonPath('reason', 'ai_error')
            ->assertJsonPath('message', 'AI tidak bisa dipakai: galat RuntimeException.');
    }

    public function test_a_comment_comes_with_its_post_and_the_other_comments_on_it(): void
    {
        $first = $this->comment('Keren videonya', ['author_username' => 'andi', 'received_at' => now()->subHour()]);
        $first->replies()->create(['action' => Reply::BALAS, 'text' => 'Makasih kak', 'mode' => 'live', 'sent_at' => now()]);
        $elsewhere = $this->comment('Di postingan lain', ['context' => ['post_permalink' => 'https://www.instagram.com/p/LAIN/']]);
        $opened = $this->comment('pkl pull ganti oli', ['context' => [
            'post_text' => 'Lagi lagi anak PKL', 'post_permalink' => 'https://www.instagram.com/p/ABC/', 'post_media' => 'VIDEO', 'post_thumbnail' => 'https://cdn.example/thumb.jpg',
        ]]);

        $this->api('GET', 'inbound/'.$opened->id, ['scope' => '*'])->assertOk()
            ->assertJsonPath('thread.post', 'Lagi lagi anak PKL')->assertJsonPath('thread.post_media', 'VIDEO')
            ->assertJsonPath('thread.post_thumbnail', 'https://cdn.example/thumb.jpg')
            ->assertJsonCount(1, 'thread.others')->assertJsonPath('thread.others.0.author', 'andi')->assertJsonPath('thread.others.0.answer', 'Makasih kak');

        $this->api('GET', 'inbound', ['scope' => '*', 'tab' => 'semua'])->assertJsonPath('rows.0.post', 'Lagi lagi anak PKL');
        $this->assertNotSame($elsewhere->id, $opened->id);
    }

    public function test_a_dm_names_the_reel_or_story_it_is_about(): void
    {
        $this->tebar->posts['acc-1'] = [['permalink' => 'https://www.instagram.com/reel/XYZ/?igsh=abc', 'text' => 'Promo kaca film akhir tahun', 'media' => ['type' => 'video']]];
        $inbound = $this->dm('Ini berapa kak?', [], [
            ['direction' => 'in', 'text' => null, 'attachments' => [['type' => 'ig_reel', 'url' => 'https://www.instagram.com/reel/XYZ/']], 'sent_at' => '2026-12-18T02:59:00.000Z'],
            ['direction' => 'in', 'text' => 'Ini berapa kak?', 'story' => ['url' => 'https://cdn.example/story.jpg'], 'sent_at' => '2026-12-18T03:00:00.000Z'],
            ['direction' => 'in', 'text' => 'foto', 'attachments' => [['type' => 'image', 'url' => 'https://cdn.example/a.jpg']], 'sent_at' => '2026-12-18T03:00:00.000Z'],
        ]);

        $this->api('GET', 'inbound/'.$inbound->id, ['scope' => '*'])->assertOk()
            ->assertJsonPath('thread.messages.0.shared', ['type' => 'reel', 'url' => 'https://www.instagram.com/reel/XYZ/', 'text' => 'Promo kaca film akhir tahun'])
            ->assertJsonPath('thread.messages.1.shared.type', 'story')
            ->assertJsonPath('thread.messages.2.shared', null);
    }

    public function test_a_branchs_recent_posts_are_listed_newest_first_and_kept_for_a_while(): void
    {
        $this->tebar->accounts[] = ['id' => 'acc-fb', 'profile_id' => self::PROFILE, 'platform' => 'facebook', 'username' => 'pitcar.fb', 'status' => 'active'];
        $this->tebar->accounts[] = ['id' => 'acc-lain', 'profile_id' => 'ws-lain', 'platform' => 'instagram', 'username' => 'cabang.lain', 'status' => 'active'];
        $this->tebar->posts = [
            'acc-1' => [
                ['permalink' => 'https://www.instagram.com/p/LAMA/', 'text' => 'Jam buka lebaran', 'published_at' => '2026-12-01T03:00:00.000Z', 'media' => ['type' => 'image', 'thumbnail_url' => 'https://cdn.example/a.jpg']],
                ['permalink' => 'https://www.instagram.com/reel/BARU/', 'text' => 'Promo ganti oli', 'published_at' => '2026-12-15T03:00:00.000Z', 'media' => ['type' => 'video']],
                ['permalink' => 'https://www.instagram.com/p/HAPUS/', 'text' => 'Sudah dihapus', 'published_at' => '2026-12-16T03:00:00.000Z', 'deleted_on_platform' => true],
            ],
            'acc-fb' => [['permalink' => 'https://facebook.com/x', 'text' => 'Tidak ikut', 'published_at' => '2026-12-17T03:00:00.000Z']],
            'acc-lain' => [['permalink' => 'https://www.instagram.com/p/LAIN/', 'text' => 'Milik cabang lain', 'published_at' => '2026-12-17T03:00:00.000Z']],
        ];

        $this->api('GET', 'branches/purbalingga/posts', ['scope' => 'purbalingga'])->assertOk()
            ->assertJsonCount(2, 'posts')->assertJsonPath('posts.0.text', 'Promo ganti oli')->assertJsonPath('posts.0.media', 'video')
            ->assertJsonPath('posts.1.thumbnail', 'https://cdn.example/a.jpg')->assertJsonPath('posts.1.account', 'pitcarservice.purbalingga');

        $this->api('GET', 'branches/purbalingga/posts', ['scope' => 'purbalingga'])->assertOk();
        $this->assertSame(1, $this->tebar->postReads);
        $this->api('GET', 'branches/purbalingga/posts', ['scope' => 'purbalingga', 'fresh' => 1])->assertOk();
        $this->assertSame(2, $this->tebar->postReads);
        $this->api('GET', 'branches/purbalingga/posts', ['scope' => 'tegal'])->assertStatus(404);
    }

    public function test_a_catalog_answer_shows_under_perlu_with_its_products(): void
    {
        $inbound = $this->comment('Bumper depan avanza ada kak?');
        $inbound->close(Inbound::REPLIED);
        Handoff::create(['inbound_id' => $inbound->id, 'branch_id' => $inbound->branch_id, 'reason' => 'kisaran_harga']);
        $inbound->replies()->create([
            'action' => Reply::BALAS, 'mode' => 'live', 'text' => 'Bumper Avanza Rp275.000 kak', 'sent_at' => now(),
            'catalog_hits' => [['id' => 12, 'name' => 'BUMPER DEPAN ALUMINIUM COR AVANZA', 'price' => 275000]],
        ]);
        $plain = $this->comment('Buka jam berapa?');
        $plain->close(Inbound::REPLIED);

        $rows = $this->api('GET', 'inbound', ['scope' => '*'])->json('rows');

        $this->assertSame([$inbound->id], array_column($rows, 'id'));
        $this->assertSame('bot sudah memberi kisaran harga', $rows[0]['handoff']['label']);
        $this->assertSame('BUMPER DEPAN ALUMINIUM COR AVANZA', $rows[0]['last']['catalog_hits'][0]['name']);
        $this->assertSame(275000, $rows[0]['last']['catalog_hits'][0]['price']);

        // CS finishes it: it leaves the queue.
        $this->api('POST', 'inbound/'.$inbound->id.'/resolve', ['scope' => '*', 'actor' => 'Rina'])->assertOk();
        $this->assertSame([], $this->api('GET', 'inbound', ['scope' => '*'])->json('rows'));
    }

    public function test_the_test_panel_returns_the_catalog_hits_and_the_handoff_of_an_answer(): void
    {
        Catalog::replace($this->branch, [['id' => 12, 'code' => null, 'name' => 'BUMPER DEPAN ALUMINIUM COR AVANZA', 'category' => 'Body', 'price' => 275000, 'in_stock' => true]]);
        $this->claude->triage = [
            'ditujukan_ke' => 'pitcar', 'nada' => 'serius', 'kategori' => 'produk', 'sembunyikan' => false,
            'balasan_oper' => 'Admin lanjut bantu ya kak 🙏', 'alasan' => 'x',
            'barang' => 'bumper depan', 'perlu_mobil' => true, 'mobil' => 'avanza', 'sudah_tanya_mobil' => false, 'tanya_mobil' => '',
        ];
        $this->claude->drafts['jawab_katalog'] = ['teks' => 'Bumper aluminium Avanza Rp275.000 kak. Model persisnya dicek admin ya 🙏', 'alasan' => 'x', 'yakin' => 0.9];

        $answered = $this->api('POST', 'test', ['scope' => '*', 'branch' => 'purbalingga', 'text' => 'Bumper depan avanza ada?']);

        $answered->assertOk()->assertJsonPath('action', Reply::BALAS)->assertJsonPath('handoff', 'bot sudah memberi kisaran harga')->assertJsonPath('catalog_hits.0.id', 12);

        $this->claude->triage = ['ditujukan_ke' => 'pitcar', 'nada' => 'santai', 'kategori' => 'info', 'sembunyikan' => false, 'balasan_oper' => 'x', 'alasan' => 'x', 'barang' => '', 'perlu_mobil' => false, 'mobil' => '', 'sudah_tanya_mobil' => false, 'tanya_mobil' => ''];
        $plain = $this->api('POST', 'test', ['scope' => '*', 'branch' => 'purbalingga', 'text' => 'Buka jam berapa?']);

        $plain->assertOk()->assertJsonPath('catalog_hits', []);
    }

    public function test_review_focus_3_an_empty_catalog_brings_back_the_old_handoff(): void
    {
        Catalog::replace($this->branch, [['id' => 12, 'code' => null, 'name' => 'BUMPER DEPAN AVANZA', 'category' => 'Body', 'price' => 275000, 'in_stock' => true]]);
        $this->api('PUT', 'branches/purbalingga/catalog', ['scope' => '*', 'items' => []])->assertOk();
        $this->claude->triage = ['ditujukan_ke' => 'pitcar', 'nada' => 'serius', 'kategori' => 'harga_booking', 'sembunyikan' => false, 'balasan_oper' => 'Admin lanjut bantu ya kak 🙏', 'alasan' => 'tanya harga'];

        $result = $this->api('POST', 'test', ['scope' => '*', 'branch' => 'purbalingga', 'text' => 'Bumper depan avanza berapa?']);

        $schema = $this->claude->calls[0]['tool']['inputSchema'];
        $this->assertNotContains('produk', $schema['properties']['kategori']['enum']);
        $result->assertOk()->assertJsonPath('action', Reply::OPER)->assertJsonPath('handoff', 'harga atau booking');
    }
}
