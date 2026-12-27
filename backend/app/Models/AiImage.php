<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiImage extends Model
{
    public const QUEUED = 'queued';

    public const RUNNING = 'running';

    public const DONE = 'done';

    public const FAILED = 'failed';

    /** A job longer than this was cut off (worker restart); the page stops waiting. */
    public const STALE_MINUTES = 6;

    protected $fillable = ['ai_message_id', 'user_id', 'prompt', 'text_in_image', 'size', 'use_logo', 'model', 'quality', 'status', 'error', 'path'];

    protected function casts(): array
    {
        return ['use_logo' => 'boolean'];
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(AiMessage::class, 'ai_message_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function waiting(): bool
    {
        return in_array($this->status, [self::QUEUED, self::RUNNING], true);
    }

    /** Width and height for the page, so the poster takes its space before it loads. */
    public function dimensions(): array
    {
        [$w, $h] = array_map('intval', explode('x', $this->size)) + [1024, 1024];

        return [$w ?: 1024, $h ?: 1024];
    }

    public static function expireStale(): void
    {
        self::whereIn('status', [self::QUEUED, self::RUNNING])
            ->where('created_at', '<', now()->subMinutes(self::STALE_MINUTES))
            ->update(['status' => self::FAILED, 'error' => 'Pembuatan poster terputus. Tekan Buat ulang.']);
    }
}
