<?php

namespace App\CsBot\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A Pitcar branch: one Tebar workspace, its Knowledge, and its switch. */
class Branch extends Model
{
    public const DRAFT = 'draft';

    public const LIVE = 'live';

    protected $table = 'csbot_branches';

    protected $fillable = [
        'name', 'slug', 'tebar_profile_id', 'is_active', 'mode', 'knowledge', 'cs_whatsapp',
        'shared_knowledge', 'shared_knowledge_at', 'catalog_at', 'catalog_count',
    ];

    protected $attributes = ['is_active' => false, 'mode' => self::DRAFT];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'shared_knowledge' => 'array', 'shared_knowledge_at' => 'datetime', 'catalog_at' => 'datetime', 'catalog_count' => 'integer'];
    }

    protected static function booted(): void
    {
        // A different workspace selector means a different workspace: what was learned about the old one goes.
        static::saving(function (Branch $branch) {
            if ($branch->isDirty('tebar_profile_id')) {
                $branch->tebar_profile_uuid = null;
            }
        });
    }

    public function catalogItems(): HasMany
    {
        return $this->hasMany(CatalogItem::class);
    }

    public function inbound(): HasMany
    {
        return $this->hasMany(Inbound::class);
    }

    /**
     * Everything the bot may state about this branch: the items published in Sokasistem that
     * are in force today, then the text kept in the panel.
     */
    public function facts(): string
    {
        $today = now('Asia/Jakarta')->toDateString();
        $parts = [];

        foreach ((array) $this->shared_knowledge as $item) {
            $start = $item['start'] ?? null;
            $end = $item['end'] ?? null;

            if (($start && $today < $start) || ($end && $today > $end)) {
                continue;
            }

            $promo = ($item['kind'] ?? '') === 'promo';
            $lines = [($promo ? 'Promo: ' : '').trim((string) ($item['name'] ?? '')), trim((string) ($item['content'] ?? ''))];

            if (filled($item['price'] ?? null)) {
                $lines[] = 'Harga: '.trim((string) $item['price']);
            }

            if ($promo && ($start || $end)) {
                $lines[] = 'Berlaku: '.($start ? 'mulai '.$start.' ' : '').($end ? 'sampai '.$end : 'tanpa batas akhir');
            }

            $parts[] = implode("\n", array_filter($lines, fn ($line) => $line !== ''));
        }

        $parts[] = trim((string) $this->knowledge);

        return trim(implode("\n\n", array_filter($parts, fn ($part) => $part !== '')));
    }

    public function isLive(): bool
    {
        return $this->mode === self::LIVE;
    }
}
