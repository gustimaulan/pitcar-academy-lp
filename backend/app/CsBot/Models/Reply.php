<?php

namespace App\CsBot\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One decision of the bot. In draft mode it is only written down; in live mode sent_at says when it went out. */
class Reply extends Model
{
    public const BALAS = 'balas';

    public const OPER = 'oper_ke_cs';

    public const ABAIKAN = 'abaikan';

    public const SEMBUNYIKAN = 'sembunyikan';

    /** Written and sent by a person, from Sokasistem. */
    public const MANUAL = 'manual';

    public const ACTION_LABELS = [
        self::BALAS => 'Balas',
        self::OPER => 'Oper ke CS',
        self::ABAIKAN => 'Abaikan',
        self::SEMBUNYIKAN => 'Sembunyikan',
        self::MANUAL => 'Dibalas CS',
    ];

    protected $table = 'csbot_replies';

    protected $fillable = [
        'inbound_id', 'action', 'category', 'text', 'reason', 'confidence', 'model',
        'input_tokens', 'output_tokens', 'cache_read_tokens', 'cache_write_tokens', 'mode', 'sent_at', 'error', 'sent_by', 'catalog_hits',
    ];

    protected function casts(): array
    {
        return ['confidence' => 'float', 'sent_at' => 'datetime', 'catalog_hits' => 'array'];
    }

    public function inbound(): BelongsTo
    {
        return $this->belongsTo(Inbound::class);
    }
}
