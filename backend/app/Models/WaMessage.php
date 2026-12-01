<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WaMessage extends Model
{
    public const IN = 'in';

    public const OUT = 'out';

    public const CUSTOMER = 'customer';

    public const AI = 'ai';

    public const TEAM = 'team';

    // Sent by this app but not by the AI: class access template, handoff notice.
    public const SYSTEM = 'system';

    public const QUEUED = 'queued';

    public const SENT = 'sent';

    public const FAILED = 'failed';

    public const RECEIVED = 'received';

    protected $fillable = [
        'wa_conversation_id', 'direction', 'sender', 'type', 'body', 'media_url',
        'provider_id', 'kirim_id', 'source', 'status', 'error', 'intent',
        'sent_at', 'processed_at',
        'model', 'input_tokens', 'output_tokens', 'cache_read_tokens', 'cache_write_tokens',
    ];

    protected function casts(): array
    {
        return [
            'sent_at' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(WaConversation::class, 'wa_conversation_id');
    }

    public function isInbound(): bool
    {
        return $this->direction === self::IN;
    }

    public function isText(): bool
    {
        return in_array($this->type, ['text', 'interactive', 'button'], true);
    }
}
