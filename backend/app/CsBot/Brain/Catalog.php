<?php

namespace App\CsBot\Brain;

use App\CsBot\Models\Branch;
use App\CsBot\Models\CatalogItem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** The branch's product catalog: stored whole, searched with customer spelling folded onto the data's. */
class Catalog
{
    /** Customer spelling => the spelling used in the data, applied per word. */
    private const WORDS = [
        'bemper' => 'bumper', 'bamper' => 'bumper', 'bumpper' => 'bumper',
        'inova' => 'innova',
        'an' => 'allnew', 'allnew' => 'allnew',
        'spion' => 'spion', 'spyon' => 'spion', 'spoin' => 'spion',
        'jok' => 'jok', 'jock' => 'jok',
        'campas' => 'kampas', 'accu' => 'aki',
    ];

    private const FILLER = ['ada', 'kak', 'min', 'gan', 'untuk', 'buat', 'yang', 'harga', 'berapa', 'ready', 'stok', 'mobil'];

    /** @param  list<array<string, mixed>>  $items  id, code, name, category, price, in_stock */
    public static function replace(Branch $branch, array $items): int
    {
        $now = now();
        $rows = [];

        foreach ($items as $item) {
            $rows[(int) $item['id']] = [
                'branch_id' => $branch->id,
                'product_id' => (int) $item['id'],
                'code' => $item['code'] ?? null,
                'name' => (string) $item['name'],
                'category' => $item['category'] ?? null,
                'price' => (int) $item['price'],
                'in_stock' => (bool) $item['in_stock'],
                'search' => mb_substr(self::normalize(($item['name'] ?? '').' '.($item['code'] ?? '').' '.($item['category'] ?? '')), 0, 700),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::transaction(function () use ($branch, $rows, $now) {
            CatalogItem::where('branch_id', $branch->id)->delete();

            foreach (array_chunk(array_values($rows), 500) as $chunk) {
                CatalogItem::insert($chunk);
            }

            $branch->update(['catalog_at' => $now, 'catalog_count' => count($rows)]);
        });

        return count($rows);
    }

    public static function normalize(string $text): string
    {
        $text = mb_strtolower($text);
        // Phrases go first: "a/n" would be split by the punctuation step.
        $text = preg_replace('/\ball[\s\-]*new\b|\ba[\/.]n\b/u', ' allnew ', $text);
        $text = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text);
        $words = preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY);

        return implode(' ', array_map(fn ($word) => self::WORDS[$word] ?? $word, $words));
    }

    /** @return Collection<int, CatalogItem> */
    public static function search(Branch $branch, string $barang, ?string $mobil, int $limit = 10): Collection
    {
        $words = array_filter(
            explode(' ', self::normalize($barang.' '.$mobil)),
            fn ($word) => $word !== '' && ! preg_match('/^(19|20)\d{2}$/', $word) && ! in_array($word, self::FILLER, true),
        );

        if ($words === []) {
            return new Collection;
        }

        $query = CatalogItem::where('branch_id', $branch->id);

        foreach (array_unique($words) as $word) {
            $query->where('search', 'like', '%'.$word.'%');
        }

        return $query->orderBy('price')->orderBy('id')->limit($limit)->get();
    }

    /**
     * The found rows as facts for ReplyGuard: one line per row, the name and every way
     * a price is commonly written, so "350rb" in an answer matches a Rp350.000 row.
     *
     * @param  Collection<int, CatalogItem>  $rows
     */
    public static function facts(Collection $rows): string
    {
        return $rows->map(fn (CatalogItem $row) => $row->name.': '.implode(' | ', self::priceForms((int) $row->price)))->implode("\n");
    }

    /** @return list<string> "Rp350.000" first, then the short forms when the amount allows them */
    public static function priceForms(int $price): array
    {
        $forms = ['Rp'.number_format($price, 0, ',', '.')];

        if ($price <= 0 || $price % 1000 !== 0) {
            return $forms;
        }

        $thousand = (string) intdiv($price, 1000);
        $forms = [...$forms, $thousand.' ribu', $thousand.'rb', $thousand.'k', 'Rp'.$thousand.' ribu', 'Rp'.$thousand.'rb'];

        // "1,25 juta" is how people write it; amounts finer than ten thousand are not.
        if ($price >= 1000000 && $price % 10000 === 0) {
            $million = rtrim(rtrim(number_format($price / 1000000, 2, ',', ''), '0'), ',');
            $forms = [...$forms, $million.' juta', $million.'jt', 'Rp'.$million.' juta', 'Rp'.$million.'jt'];
        }

        return $forms;
    }
}
