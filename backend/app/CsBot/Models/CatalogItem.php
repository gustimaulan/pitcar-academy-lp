<?php

namespace App\CsBot\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One product of a branch's Odoo catalog, with the normalized text the bot searches in. */
class CatalogItem extends Model
{
    protected $table = 'csbot_catalog_items';

    protected $fillable = ['branch_id', 'product_id', 'code', 'name', 'category', 'price', 'in_stock', 'search'];

    protected function casts(): array
    {
        return ['product_id' => 'integer', 'price' => 'integer', 'in_stock' => 'boolean'];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
