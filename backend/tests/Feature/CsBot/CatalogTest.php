<?php

namespace Tests\Feature\CsBot;

use App\CsBot\Brain\Catalog;
use App\CsBot\Models\Branch;
use Illuminate\Testing\TestResponse;

class CatalogTest extends CsBotTestCase
{
    private const TOKEN = 'desk-token-for-tests';

    protected function setUp(): void
    {
        parent::setUp();
        config(['csbot.desk.token' => self::TOKEN]);
    }

    private function sendCatalog(array $items, string $scope = 'purbalingga'): TestResponse
    {
        return $this->withToken(self::TOKEN)->json('PUT', '/api/csbot/v1/branches/purbalingga/catalog', [
            'scope' => $scope, 'items' => $items, 'sent_at' => null,
        ]);
    }

    /** @return array<string, mixed> */
    private function item(int $id, string $name, int $price = 100000, bool $inStock = true): array
    {
        return ['id' => $id, 'code' => 'P'.$id, 'name' => $name, 'category' => 'Body', 'price' => $price, 'in_stock' => $inStock];
    }

    /** @param list<array<string, mixed>> $items */
    private function load(array $items): void
    {
        Catalog::replace($this->branch, $items);
    }

    public function test_a_catalog_replaces_the_last_one_and_counts_its_rows(): void
    {
        $this->sendCatalog([$this->item(1, 'Kampas rem'), $this->item(2, 'Oli mesin')])
            ->assertOk()->assertJsonPath('catalog_count', 2)->assertJsonPath('slug', 'purbalingga');
        $this->assertNotNull($this->branch->fresh()->catalog_at);

        $this->sendCatalog([$this->item(3, 'Filter udara')])->assertOk()->assertJsonPath('catalog_count', 1);
        $this->assertSame([3], $this->branch->catalogItems()->pluck('product_id')->all());

        $this->sendCatalog([])->assertOk()->assertJsonPath('catalog_count', 0);
        $this->assertSame(0, $this->branch->catalogItems()->count());
    }

    public function test_a_catalog_is_refused_without_the_token_or_for_another_branch(): void
    {
        $this->json('PUT', '/api/csbot/v1/branches/purbalingga/catalog', ['scope' => 'purbalingga', 'items' => []])->assertStatus(401);

        Branch::create(['name' => 'Pitcar Tegal', 'slug' => 'tegal', 'tebar_profile_id' => 'tegal']);
        $this->sendCatalog([], 'tegal')->assertStatus(404);
    }

    public function test_search_ignores_the_year_and_spelling_and_orders_by_price(): void
    {
        $this->load([
            $this->item(1, 'BUMPER DEPAN TRD AVANZA', 800000),
            $this->item(2, 'BUMPER DEPAN ALUMINIUM AVANZA', 275000),
            $this->item(3, 'BUMPER DEPAN INNOVA', 900000),
        ]);

        $this->assertSame(
            ['BUMPER DEPAN ALUMINIUM AVANZA', 'BUMPER DEPAN TRD AVANZA'],
            Catalog::search($this->branch, 'bemper depan', 'Avanza 2019')->pluck('name')->all(),
        );
        $this->assertSame(['BUMPER DEPAN INNOVA'], Catalog::search($this->branch, 'bemper', 'inova')->pluck('name')->all());
    }

    public function test_all_new_written_three_ways_finds_the_same_row(): void
    {
        $this->load([$this->item(1, 'BUMPER ALL NEW AVANZA')]);

        foreach (['all new avanza', 'a/n avanza', 'AN avanza'] as $mobil) {
            $this->assertCount(1, Catalog::search($this->branch, 'bumper', $mobil), $mobil);
        }
    }

    public function test_search_returns_at_most_ten_rows(): void
    {
        $this->load(array_map(fn ($i) => $this->item($i, 'Kampas rem Avanza '.$i, $i * 1000), range(1, 15)));

        $this->assertCount(10, Catalog::search($this->branch, 'kampas', 'avanza'));
    }
}
