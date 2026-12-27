<?php

namespace Tests\Feature\CsBot;

use App\CsBot\Brain\Catalog;
use App\CsBot\Brain\ReplyGuard;
use App\CsBot\Models\CatalogItem;
use App\CsBot\Models\Inbound;
use Illuminate\Support\Collection;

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

    public function test_a_bare_amount_after_a_price_word_is_read_as_thousands(): void
    {
        $guard = new ReplyGuard;
        $extra = Catalog::facts(new Collection([new CatalogItem(['name' => 'BUMPER ALUMINIUM AVANZA', 'price' => 275000])]));

        $this->assertFalse($guard->factsKnown('Bumper Avanza mulai 250 kak', $this->branch, $extra));
        $this->assertTrue($guard->factsKnown('Bumper Avanza mulai 275 kak', $this->branch, $extra));
        $this->assertTrue($guard->factsKnown('Avanza 2019 mulai Rp275.000', $this->branch, $extra));
        $this->assertTrue($guard->factsKnown('Bumper untuk 2 pintu kak', $this->branch, $extra));
        $this->assertTrue($guard->factsKnown('Ukuran 15 inci, Rp275.000 kak', $this->branch, $extra));
    }

    public function test_review_focus_4_a_catalog_price_passes_in_any_common_form(): void
    {
        $extra = Catalog::facts(new Collection([new CatalogItem(['name' => 'BUMPER DEPAN AVANZA', 'price' => 350000])]));
        $guard = new ReplyGuard;

        foreach (['Rp350.000', '350 ribu', '350rb', 'Rp 350rb', 'Rp350 ribu', '350k', 'mulai Rp350.000, tahunnya dicek admin'] as $text) {
            $this->assertTrue($guard->factsKnown('Bumper Avanza '.$text.' kak', $this->branch, $extra), $text);
        }

        // Same digits, different amount: a prefix, a tail, another unit, or a bare number is not the price.
        foreach (['Rp300.000', 'Rp35.000', '50rb', 'Rp3.500.000', 'Rp350 juta', 'Rp350 jt', 'Rp350', '250.000', 'harga 250000', 'IDR 250.000'] as $text) {
            $this->assertFalse($guard->factsKnown('Bumper Avanza '.$text.' kak', $this->branch, $extra), $text);
        }

        foreach (['350.000', 'harga 350000', 'IDR 350.000'] as $text) {
            $this->assertTrue($guard->factsKnown('Bumper Avanza '.$text.' kak', $this->branch, $extra), $text);
        }

        // An estimate with "-an" is still an amount: the right one passes, a wrong one is held.
        $bumper = Catalog::facts(new Collection([new CatalogItem(['name' => 'BUMPER ALUMINIUM AVANZA', 'price' => 275000])]));
        foreach (['250 ribuan', 'kisaran 250 ribuan', '250ribuan', '250rban', '2 jutaan', '250 jtan', '200-an ribu', '250.000an', 'Rp275.000 atau 250 ribuan', 'Rp2.000', '2.000'] as $text) {
            $this->assertFalse($guard->factsKnown('Bumper Avanza '.$text.' kak', $this->branch, $bumper), $text);
        }
        foreach (['275 ribuan', 'Rp275 ribuan', '275rban', '275.000an', 'Rp275.000 untuk Avanza 2019'] as $text) {
            $this->assertTrue($guard->factsKnown('Bumper Avanza '.$text.' kak', $this->branch, $bumper), $text);
        }

        $small = Catalog::facts(new Collection([new CatalogItem(['name' => 'PEWANGI', 'price' => 1000])]));
        $this->assertTrue($guard->factsKnown('Pewangi Rp1.000 kak', $this->branch, $small));
        $this->assertFalse($guard->factsKnown('Pewangi Rp1 juta kak', $this->branch, $small));

        $million = Catalog::facts(new Collection([new CatalogItem(['name' => 'KACA FILM', 'price' => 1250000])]));
        $this->assertFalse($guard->factsKnown('Kaca film Rp1,25 ribu kak', $this->branch, $million));
        $this->assertTrue($guard->factsKnown('Kaca film Rp1,25 juta kak', $this->branch, $million));

        // Years, known phone numbers, numbers in a row's name, and Knowledge prices are not catalog prices to check.
        $this->assertTrue($guard->factsKnown('Bumper Avanza 2019 Rp350.000, tanya admin di 0812-0000-0001 ya kak', $this->branch, $extra));
        $this->assertTrue($guard->factsKnown('Ada juga promo ganti oli Rp150.000 kak', $this->branch, $extra));
        $named = Catalog::facts(new Collection([new CatalogItem(['name' => 'LAMPU LED H4 6000K AVANZA 1300', 'price' => 350000])]));
        $this->assertTrue($guard->factsKnown('Ada LAMPU LED H4 6000K AVANZA 1300 Rp350 ribu kak', $this->branch, $named));
        $this->assertFalse($guard->factsKnown('Ada lampu 1400 Rp350 ribu kak', $this->branch, $named));

        // Without the rows the same price is unknown.
        $this->assertFalse($guard->factsKnown('Bumper Avanza Rp350.000 kak', $this->branch));
        $this->assertNotNull($guard->clean('Bumper Avanza 350rb kak', Inbound::COMMENT, $this->branch, null, $extra));
    }

    public function test_catalog_price_forms_cover_thousands_and_millions(): void
    {
        $this->assertSame(['Rp350.000', '350 ribu', '350rb', '350k', 'Rp350 ribu', 'Rp350rb'], Catalog::priceForms(350000));

        $million = Catalog::priceForms(1250000);
        foreach (['Rp1.250.000', '1,25 juta', '1,25jt', 'Rp1,25 juta'] as $form) {
            $this->assertContains($form, $million);
        }
        $this->assertContains('1 juta', Catalog::priceForms(1000000));
        $this->assertSame(['Rp275.500'], Catalog::priceForms(275500));
    }

    public function test_an_empty_reply_is_refused(): void
    {
        $this->assertNull($this->clean("  \n "));
    }
}
