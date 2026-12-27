<?php

namespace Tests\Feature\CsBot;

use App\CsBot\Brain\Catalog;
use App\CsBot\Brain\Decider;
use App\CsBot\Models\Reply;
use PHPUnit\Framework\Attributes\DataProvider;

class CatalogDecisionTest extends CsBotTestCase
{
    private const HANDOFF_WORDS = 'Soal bumper depan, admin cabang lanjut bantu lewat DM ya kak 🙏';

    /** @param list<array<string, mixed>> $items */
    private function load(array $items): void
    {
        Catalog::replace($this->branch, $items);
        $this->branch->refresh();
    }

    /** @return array<string, mixed> */
    private function item(int $id, string $name, int $price, bool $inStock = true, string $category = 'Body'): array
    {
        return ['id' => $id, 'code' => null, 'name' => $name, 'category' => $category, 'price' => $price, 'in_stock' => $inStock];
    }

    /** @param array<string, mixed> $overrides */
    private function triageProduct(array $overrides = []): void
    {
        $this->claude->triage = [
            'ditujukan_ke' => 'pitcar', 'nada' => 'serius', 'kategori' => 'produk', 'sembunyikan' => false,
            'balasan_oper' => self::HANDOFF_WORDS, 'alasan' => 'tanya harga bumper',
            'barang' => 'bumper depan', 'perlu_mobil' => true, 'mobil' => '', 'sudah_tanya_mobil' => false,
            'tanya_mobil' => 'Untuk mobil apa kak bumper depannya? Biar Mincar cek dulu ya 🙏',
            ...$overrides,
        ];
    }

    private function avanzaCatalog(): void
    {
        $this->load([
            $this->item(11, 'BUMPER DEPAN TRD+LED AVANZA', 800000),
            $this->item(12, 'BUMPER DEPAN ALUMINIUM COR AVANZA', 275000),
            $this->item(13, 'BUMPER DEPAN INNOVA', 900000),
        ]);
    }

    /** @return array{action: string, decision: array<string, mixed>, usage: array<string, int>, read: array<string, mixed>} */
    private function decide(string $text = 'Bumper depan ada kak?'): array
    {
        return app(Decider::class)->decide($this->comment($text), $text);
    }

    public function test_without_a_catalog_the_triage_schema_and_handoff_are_unchanged(): void
    {
        $this->claude->triage = ['ditujukan_ke' => 'pitcar', 'nada' => 'serius', 'kategori' => 'harga_booking', 'sembunyikan' => false, 'balasan_oper' => self::HANDOFF_WORDS, 'alasan' => 'tanya harga'];

        $result = $this->decide();

        $schema = $this->claude->calls[0]['tool']['inputSchema'];
        $this->assertArrayNotHasKey('barang', $schema['properties']);
        $this->assertNotContains('produk', $schema['properties']['kategori']['enum']);
        $this->assertSame(['ditujukan_ke', 'nada', 'kategori', 'sembunyikan', 'balasan_oper', 'alasan'], $schema['required']);
        $this->assertSame(Reply::OPER, $result['action']);
        $this->assertSame('harga_booking', $result['decision']['handoff']);
        $this->assertCount(1, $this->claude->calls);
        $this->assertSame(500, $this->claude->calls[0]['maxTokens']);

        // Without a catalog a "produk" answer is not a category this branch knows.
        $this->triageProduct();
        $this->assertSame('tidak_yakin', $this->decide()['decision']['handoff']);
    }

    public function test_the_car_question_never_claims_the_product_is_available(): void
    {
        $this->avanzaCatalog();
        $this->decide();

        $description = $this->claude->calls[0]['tool']['inputSchema']['properties']['tanya_mobil']['description'];
        $this->assertStringContainsString('Jangan bilang barangnya ada atau tersedia; stok baru dicek setelah tipe mobilnya diketahui.', $description);
    }

    /** @return array<string, array{0: ?int}> */
    public static function unusableCatalogs(): array
    {
        return ['stale' => [25], 'never pushed' => [null]];
    }

    #[DataProvider('unusableCatalogs')]
    public function test_a_stale_or_unpushed_catalog_acts_like_no_catalog(?int $hoursOld): void
    {
        $this->avanzaCatalog();
        $this->branch->update(['catalog_at' => $hoursOld === null ? null : now()->subHours($hoursOld)]);
        $this->branch->refresh();
        $this->claude->triage = ['ditujukan_ke' => 'pitcar', 'nada' => 'serius', 'kategori' => 'harga_booking', 'sembunyikan' => false, 'balasan_oper' => self::HANDOFF_WORDS, 'alasan' => 'tanya harga'];

        $result = $this->decide();

        $schema = $this->claude->calls[0]['tool']['inputSchema'];
        $this->assertArrayNotHasKey('barang', $schema['properties']);
        $this->assertNotContains('produk', $schema['properties']['kategori']['enum']);
        $this->assertSame(500, $this->claude->calls[0]['maxTokens']);
        $this->assertSame('harga_booking', $result['decision']['handoff']);
    }

    public function test_a_catalog_pushed_hours_ago_is_still_used(): void
    {
        $this->avanzaCatalog();
        $this->branch->update(['catalog_at' => now()->subHours(23)]);
        $this->branch->refresh();
        $this->triageProduct();

        $this->decide();

        $this->assertContains('produk', $this->claude->calls[0]['tool']['inputSchema']['properties']['kategori']['enum']);
    }

    public function test_a_product_that_needs_a_car_asks_for_the_car_first(): void
    {
        $this->avanzaCatalog();
        $this->triageProduct();

        $result = $this->decide();

        $schema = $this->claude->calls[0]['tool']['inputSchema'];
        $this->assertContains('produk', $schema['properties']['kategori']['enum']);
        $this->assertContains('barang', $schema['required']);
        $this->assertStringContainsString('harga_booking, komplain, dan produk', $schema['properties']['balasan_oper']['description']);
        $this->assertSame(700, $this->claude->calls[0]['maxTokens']);
        $this->assertSame(Reply::BALAS, $result['action']);
        $this->assertSame('Untuk mobil apa kak bumper depannya? Biar Mincar cek dulu ya 🙏', $result['decision']['text']);
        $this->assertSame('produk', $result['decision']['category']);
        $this->assertSame(1.0, $result['decision']['confidence']);
        $this->assertArrayNotHasKey('handoff', $result['decision']);
        $this->assertArrayNotHasKey('catalog_hits', $result['decision']);
        $this->assertCount(1, $this->claude->calls);
    }

    public function test_a_car_question_that_fails_the_guard_falls_back_to_the_fixed_sentence(): void
    {
        $this->avanzaCatalog();
        $this->triageProduct(['tanya_mobil' => 'Bumper depan mulai Rp99.000 kak, mobilnya apa?']);

        $result = $this->decide();

        $this->assertSame(Reply::BALAS, $result['action']);
        $this->assertSame('Untuk mobil apa kak bumper depan-nya? Biar Mincar cek dulu ya 🙏', $result['decision']['text']);
    }

    public function test_the_car_is_asked_only_once(): void
    {
        $this->avanzaCatalog();
        $this->triageProduct(['sudah_tanya_mobil' => true, 'tanya_mobil' => '']);

        $result = $this->decide();

        $this->assertSame(Reply::OPER, $result['action']);
        $this->assertSame('harga_booking', $result['decision']['handoff']);
        $this->assertSame(self::HANDOFF_WORDS, $result['decision']['text']);
        $this->assertCount(1, $this->claude->calls);
    }

    public function test_a_product_without_a_keyword_is_handed_off(): void
    {
        $this->avanzaCatalog();
        $this->triageProduct(['barang' => '  ']);

        $result = $this->decide();

        $this->assertSame(Reply::OPER, $result['action']);
        $this->assertSame('harga_booking', $result['decision']['handoff']);
        $this->assertCount(1, $this->claude->calls);
    }

    public function test_a_found_product_is_answered_with_a_price_and_still_handed_to_cs(): void
    {
        $this->avanzaCatalog();
        $this->triageProduct(['mobil' => 'avanza', 'tanya_mobil' => '']);
        $text = 'Untuk Avanza ada bumper aluminium mulai Rp275 ribu, bumper TRD+LED Rp800.000. Tahun dan model persisnya dicek admin ya kak 🙏';
        $this->claude->drafts['jawab_katalog'] = ['teks' => $text, 'alasan' => 'dua bumper Avanza tersedia', 'yakin' => 0.9];

        $result = $this->decide('Bumper depan avanza ada kak?');

        $this->assertSame(Reply::BALAS, $result['action']);
        $this->assertSame($text, $result['decision']['text']);
        $this->assertSame('kisaran_harga', $result['decision']['handoff']);
        $this->assertSame('produk', $result['decision']['category']);
        $this->assertSame([12, 11], array_column($result['decision']['catalog_hits'], 'id'));
        $this->assertSame(['id' => 12, 'name' => 'BUMPER DEPAN ALUMINIUM COR AVANZA', 'price' => 275000], $result['decision']['catalog_hits'][0]);

        $this->assertCount(2, $this->claude->calls);
        $this->assertSame(700, $this->claude->calls[0]['maxTokens']);
        $answer = $this->claude->calls[1];
        $this->assertSame('jawab_katalog', $answer['tool']['name']);
        $this->assertSame(['teks', 'alasan', 'yakin'], $answer['tool']['inputSchema']['required']);
        $user = $answer['messages'][0]['content'];
        $this->assertStringContainsString('<katalog_cocok>', $user);
        $this->assertStringContainsString('BUMPER DEPAN ALUMINIUM COR AVANZA', $user);
        $this->assertStringContainsString('Rp275.000', $user);
        $this->assertStringNotContainsString('INNOVA', $user);
    }

    public function test_a_price_not_in_the_found_rows_is_held(): void
    {
        $this->avanzaCatalog();
        $this->triageProduct(['mobil' => 'avanza', 'tanya_mobil' => '']);
        $this->claude->drafts['jawab_katalog'] = ['teks' => 'Bumper depan Avanza Rp250.000 kak', 'alasan' => 'x', 'yakin' => 0.95];

        $result = $this->decide();

        $this->assertSame(Reply::OPER, $result['action']);
        $this->assertSame('harga_booking', $result['decision']['handoff']);
        $this->assertSame(self::HANDOFF_WORDS, $result['decision']['text']);
        $this->assertArrayNotHasKey('catalog_hits', $result['decision']);
    }

    public function test_a_bare_amount_not_in_the_found_rows_is_held(): void
    {
        $this->avanzaCatalog();
        $this->triageProduct(['mobil' => 'avanza', 'tanya_mobil' => '']);
        foreach (['Bumper Avanza 250.000 kak', 'Bumper Avanza kisaran 250 ribuan kak'] as $text) {
            $this->claude->drafts['jawab_katalog'] = ['teks' => $text, 'alasan' => 'x', 'yakin' => 0.95];

            $result = $this->decide();

            $this->assertSame(Reply::OPER, $result['action'], $text);
            $this->assertSame('harga_booking', $result['decision']['handoff'], $text);
        }
    }

    public function test_a_correct_answer_that_names_the_year_still_goes_out(): void
    {
        $this->avanzaCatalog();
        $this->triageProduct(['mobil' => 'avanza 2019', 'tanya_mobil' => '']);
        $text = 'Untuk Avanza 2019 ada bumper aluminium Rp275.000, tahun dan model persisnya dicek admin ya kak 🙏';
        $this->claude->drafts['jawab_katalog'] = ['teks' => $text, 'alasan' => 'bumper Avanza tersedia', 'yakin' => 0.9];

        $result = $this->decide('Bumper depan avanza 2019 ada kak?');

        $this->assertSame(Reply::BALAS, $result['action']);
        $this->assertSame($text, $result['decision']['text']);
        $this->assertSame('kisaran_harga', $result['decision']['handoff']);
    }

    public function test_an_unsure_catalog_answer_is_handed_off(): void
    {
        $this->avanzaCatalog();
        $this->triageProduct(['mobil' => 'avanza', 'tanya_mobil' => '']);
        $this->claude->drafts['jawab_katalog'] = ['teks' => 'Bumper aluminium Avanza Rp275.000 kak', 'alasan' => 'x', 'yakin' => 0.3];

        $result = $this->decide();

        $this->assertSame(Reply::OPER, $result['action']);
        $this->assertSame('harga_booking', $result['decision']['handoff']);
    }

    public function test_out_of_stock_rows_are_never_offered(): void
    {
        $this->load([$this->item(21, 'BUMPER DEPAN AVANZA', 500000, inStock: false)]);
        $this->triageProduct(['mobil' => 'avanza', 'tanya_mobil' => '']);

        $result = $this->decide();

        $this->assertSame(Reply::OPER, $result['action']);
        $this->assertSame('harga_booking', $result['decision']['handoff']);
        $this->assertSame(self::HANDOFF_WORDS, $result['decision']['text']);
        $this->assertCount(1, $this->claude->calls);
    }

    public function test_a_joke_about_a_product_between_commenters_gets_a_light_answer(): void
    {
        $this->avanzaCatalog();
        $this->triageProduct(['ditujukan_ke' => 'orang_lain', 'nada' => 'bercanda', 'mobil' => 'avanza']);

        $result = $this->decide('Bumper avanza lu penyok mulu wkwk');

        $this->assertSame(Reply::BALAS, $result['action']);
        $this->assertSame('ringan', $result['decision']['category']);
        $this->assertSame('putuskan', $this->claude->calls[1]['tool']['name']);
    }

    public function test_a_universal_product_is_searched_without_asking_for_a_car(): void
    {
        $this->load([
            $this->item(31, 'KACA FILM 3M BLACK BEAUTY', 1250000, category: 'Kaca Film'),
            $this->item(32, 'BUMPER DEPAN AVANZA', 500000),
        ]);
        $this->triageProduct(['barang' => 'kaca film', 'perlu_mobil' => false, 'mobil' => '', 'tanya_mobil' => '']);
        $this->claude->drafts['jawab_katalog'] = ['teks' => 'Ada kaca film 3M mulai 1,25 juta kak, detailnya dicek admin ya 🙏', 'alasan' => 'kaca film tersedia', 'yakin' => 0.9];

        $result = $this->decide('Kaca film ada kak?');

        $this->assertSame(Reply::BALAS, $result['action']);
        $this->assertSame('kisaran_harga', $result['decision']['handoff']);
        $this->assertSame([31], array_column($result['decision']['catalog_hits'], 'id'));
        $this->assertCount(2, $this->claude->calls);
    }
}
