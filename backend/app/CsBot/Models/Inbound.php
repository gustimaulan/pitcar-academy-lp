<?php

namespace App\CsBot\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** A comment or a DM the bot has seen, and what became of it. */
class Inbound extends Model
{
    public const COMMENT = 'comment';

    public const DM = 'dm';

    public const PENDING = 'pending';

    public const DRAFTED = 'drafted';

    public const REPLIED = 'replied';

    public const HANDED_OFF = 'handed_off';

    public const IGNORED = 'ignored';

    public const HIDDEN = 'hidden';

    public const SKIPPED = 'skipped';

    public const FAILED = 'failed';

    public const STATUS_LABELS = [
        self::PENDING => 'Menunggu',
        self::DRAFTED => 'Draf',
        self::REPLIED => 'Dibalas',
        self::HANDED_OFF => 'Dioper ke CS',
        self::IGNORED => 'Diabaikan',
        self::HIDDEN => 'Disembunyikan',
        self::SKIPPED => 'Dilewati',
        self::FAILED => 'Gagal',
    ];

    protected $table = 'csbot_inbound';

    protected $fillable = [
        'branch_id', 'kind', 'tebar_id', 'conversation_id', 'account_id', 'account_username', 'platform',
        'author_username', 'author_name', 'text', 'context', 'received_at', 'status', 'skip_reason', 'processed_at',
    ];

    protected $attributes = ['status' => self::PENDING];

    protected function casts(): array
    {
        return ['context' => 'array', 'received_at' => 'datetime', 'processed_at' => 'datetime'];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function replies(): HasMany
    {
        return $this->hasMany(Reply::class);
    }

    public function latestReply(): HasOne
    {
        return $this->hasOne(Reply::class)->latestOfMany();
    }

    public function handoff(): HasOne
    {
        return $this->hasOne(Handoff::class);
    }

    public function isComment(): bool
    {
        return $this->kind === self::COMMENT;
    }

    /** The comment id for a comment, the conversation id for a DM: what Tebar's tools take. */
    public function target(): string
    {
        return $this->isComment() ? $this->tebar_id : (string) $this->conversation_id;
    }

    public function close(string $status, ?string $reason = null): void
    {
        $this->forceFill(['status' => $status, 'skip_reason' => $reason, 'processed_at' => now()])->save();
    }
}
