<?php

namespace Tests\Feature\CsBot;

use App\CsBot\Brain\ReplyGuard;
use App\CsBot\Models\Inbound;

class ReplyGuardTest extends CsBotTestCase
{
    private function clean(string $text, string $kind = Inbound::COMMENT): ?string
    {
        return (new ReplyGuard)->clean($text, $kind, $this->branch);
    }

    public function test_markdown_and_long_dashes_are_removed(): void
    {
        $this->assertSame('Siap kak, buka Senin sampai Sabtu, 08.00-17.00 ya', $this->clean("**Siap kak** \u{2014} buka Senin sampai Sabtu, 08.00\u{2013}17.00 ya"));
    }

    public function test_a_dm_is_cut_at_a_sentence_under_1000_characters_and_a_comment_under_2200(): void
    {
        $long = str_repeat('Mobil perlu servis berkala supaya awet. ', 80);

        $dm = $this->clean($long, Inbound::DM);
        $this->assertLessThanOrEqual(1000, mb_strlen($dm));
        $this->assertStringEndsWith('.', $dm);

        $this->assertLessThanOrEqual(2200, mb_strlen($this->clean($long)));
        $this->assertGreaterThan(1000, mb_strlen($this->clean($long)));
    }

    public function test_a_tiktok_comment_reply_stays_under_150_characters(): void
    {
        $reply = (new ReplyGuard)->clean(str_repeat('Mobil perlu servis berkala supaya awet. ', 10), Inbound::COMMENT, $this->branch, 'tiktok');

        $this->assertLessThanOrEqual(150, mb_strlen($reply));
        $this->assertStringEndsWith('.', $reply);
        $this->assertLessThanOrEqual(150, mb_strlen(config('csbot.templates.comment')));
    }

    public function test_a_link_must_be_in_the_branch_knowledge(): void
    {
        $this->assertNotNull($this->clean('Booking di sini ya kak: https://wa.me/6281200000001'));
        $this->assertNull($this->clean('Booking di sini ya kak: https://wa.me/6289999999999'));
        $this->assertNull($this->clean('Cek promo di pitcar-promo.com ya kak'));
    }

    public function test_a_phone_number_must_be_in_the_branch_knowledge(): void
    {
        $this->assertNotNull($this->clean('Hubungi 0812-0000-0001 ya kak'));
        $this->assertNull($this->clean('Hubungi 0857 1234 5678 ya kak'));
        $this->assertNotNull($this->clean('Buka 08.00 sampai 17.00 WIB ya kak'));
    }

    public function test_a_price_must_be_in_the_branch_knowledge(): void
    {
        $this->assertNotNull($this->clean('Promo ganti oli Rp150.000 ya kak'));
        $this->assertNull($this->clean('Ganti oli cuma Rp99.000 kak'));
        $this->assertNull($this->clean('Sekitar 200 ribu kak'));
        $this->assertNull($this->clean('Mulai 150rb aja kak'));
    }

    public function test_an_empty_reply_is_refused(): void
    {
        $this->assertNull($this->clean("  \n "));
    }
}
