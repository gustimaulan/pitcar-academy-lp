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

    protected $fillable = ['name', 'slug', 'tebar_profile_id', 'is_active', 'mode', 'knowledge', 'cs_whatsapp'];

    protected $attributes = ['is_active' => false, 'mode' => self::DRAFT];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function inbound(): HasMany
    {
        return $this->hasMany(Inbound::class);
    }

    public function isLive(): bool
    {
        return $this->mode === self::LIVE;
    }
}
