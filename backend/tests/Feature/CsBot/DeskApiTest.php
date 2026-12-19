<?php

namespace Tests\Feature\CsBot;

use App\CsBot\Brain\Prompt;
use App\CsBot\Brain\ReplyGuard;
use App\CsBot\Models\Branch;
use App\CsBot\Models\Handoff;
use App\CsBot\Models\Inbound;
use App\CsBot\Models\Reply;
use App\CsBot\Responder;
use App\CsBot\Settings;
use App\CsBot\Tebar\TebarError;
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
            ->assertStatus(502)->assertJsonPath('reason', 'send_failed')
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
}
