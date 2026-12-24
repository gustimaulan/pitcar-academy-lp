<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class ScalevPurchase extends Model
{
    /**
     * Scalev stopped being a sales channel in December 2026. Reports count a
     * Scalev purchase as a sale only before this moment, Jakarta time; rows
     * after it still sync for the sales popup and class access.
     */
    public const SALES_CUTOFF = '2026-12-01 00:00:00';

    public const SALES_CUTOFF_TIMEZONE = 'Asia/Jakarta';

    protected $primaryKey = 'order_id';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'order_id',
        'customer_name',
        'customer_city',
        'product_name',
        'amount',
        'purchased_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'purchased_at' => 'datetime',
        ];
    }

    /** The cutoff in UTC, as purchased_at is stored: 30 Nov 2026 17:00. */
    public static function salesCutoff(): CarbonImmutable
    {
        return CarbonImmutable::parse(self::SALES_CUTOFF, self::SALES_CUTOFF_TIMEZONE)->utc();
    }

    /** Purchases reports count as sales: those before the cutoff. */
    public function scopeCountedAsSale(Builder $query): Builder
    {
        return $query->where('purchased_at', '<', self::salesCutoff());
    }

    /**
     * Social proof needs a first name, not a doxxed customer. Keep the first
     * token whole and truncate the rest to initials: "Budi Santoso" becomes
     * "Budi S." and a single-word name stays as-is.
     */
    public function maskedName(): string
    {
        return self::mask($this->customer_name);
    }

    /** "Budi Santoso" becomes "Budi S."; shared with checkout orders in the same feed. */
    public static function mask(?string $name): string
    {
        $parts = preg_split('/\s+/', trim((string) $name), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if (count($parts) < 2) {
            return $parts[0] ?? 'Pembeli';
        }

        return $parts[0].' '.strtoupper(mb_substr($parts[1], 0, 1)).'.';
    }

    /**
     * Keys from services.scalev.products whose patterns appear in this
     * order's product names, in config order. Same case-insensitive
     * "contains" rule the feed's SQL filter uses.
     *
     * @return list<string>
     */
    public function productKeys(): array
    {
        $names = mb_strtolower((string) $this->product_name);
        $keys = [];

        foreach ((array) config('services.scalev.products', []) as $key => $patterns) {
            foreach ((array) $patterns as $pattern) {
                if ($names !== '' && str_contains($names, mb_strtolower($pattern))) {
                    $keys[] = (string) $key;

                    break;
                }
            }
        }

        return $keys;
    }

    /**
     * Shape consumed by the public sales-popup endpoint: first name, when
     * they bought, and which classes as config keys (the page owns the
     * label). Nothing beyond this (no city, no Scalev product name, no
     * order id) may leak to visitors.
     *
     * @return array{name: string, purchased_at: string, products: list<string>}
     */
    public function toPopupData(): array
    {
        return [
            'name' => $this->maskedName(),
            'purchased_at' => $this->purchased_at->toIso8601String(),
            'products' => $this->productKeys(),
        ];
    }
}
