<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AiMessage extends Model
{
    public const PENDING = 'pending';

    public const DONE = 'done';

    public const FAILED = 'failed';

    /** A new message moves its chat to the top of the list. */
    protected $touches = ['conversation'];

    protected $fillable = ['conversation_id', 'role', 'content', 'status', 'error', 'provider', 'model', 'motion', 'motion_at', 'input_tokens', 'output_tokens', 'cache_read_tokens', 'cache_write_tokens'];

    protected function casts(): array
    {
        return ['motion' => 'array', 'motion_at' => 'datetime'];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AiConversation::class, 'conversation_id');
    }

    public function images(): HasMany
    {
        return $this->hasMany(AiImage::class)->orderBy('id');
    }
}
