<?php

namespace App\Models;

use App\Services\WhatsAppAi\Settings;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A customer's WhatsApp chat with the academy number, keyed by phone. */
class WaConversation extends Model
{
    public const STATUS_AI = 'ai';

    public const STATUS_HANDED_OFF = 'handed_off';

    public const STATUS_PAUSED = 'paused';

    public const STATUS_HUMAN = 'human';

    public const STATUSES = [
        self::STATUS_AI => 'AI aktif',
        self::STATUS_HANDED_OFF => 'Diserahkan ke CS',
        self::STATUS_PAUSED => 'AI dijeda',
        self::STATUS_HUMAN => 'Dibalas tim',
    ];

    protected $fillable = [
        'phone', 'name', 'phone_number_id', 'kirim_conversation_id', 'kirim_contact_id', 'lead_id',
        'last_inbound_at', 'last_message_at', 'last_message_preview',
        'handed_off_at', 'handoff_reason', 'handoff_summary', 'handoff_label_at',
        'ai_paused_at', 'ai_paused_by', 'human_replied_at', 'media_notice_at',
    ];

    protected function casts(): array
    {
        return [
            'last_inbound_at' => 'datetime',
            'last_message_at' => 'datetime',
            'handed_off_at' => 'datetime',
            'handoff_label_at' => 'datetime',
            'ai_paused_at' => 'datetime',
            'human_replied_at' => 'datetime',
            'media_notice_at' => 'datetime',
        ];
    }

    public function messages(): HasMany
    {
        return $this->hasMany(WaMessage::class)->orderBy('sent_at')->orderBy('id');
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function pausedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ai_paused_by');
    }

    public function isHandedOff(): bool
    {
        return $this->handed_off_at !== null;
    }

    public function isPaused(): bool
    {
        return $this->ai_paused_at !== null;
    }

    /** Someone from the team wrote in this chat within the last $hours hours. */
    public function humanRepliedWithin(int $hours): bool
    {
        return $this->human_replied_at !== null && $this->human_replied_at->gt(now()->subHours(max(0, $hours)));
    }

    /** Free-form text is only allowed within 24 hours of the customer's last message. */
    public function windowOpen(): bool
    {
        return $this->last_inbound_at !== null && $this->last_inbound_at->gt(now()->subHours(24));
    }

    /** What the panel shows. Handed off beats paused beats "team replied". */
    public function status(): string
    {
        return match (true) {
            $this->isHandedOff() => self::STATUS_HANDED_OFF,
            $this->isPaused() => self::STATUS_PAUSED,
            $this->humanRepliedWithin((int) Settings::humanSilenceHours()) => self::STATUS_HUMAN,
            default => self::STATUS_AI,
        };
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status()];
    }

    public function displayName(): string
    {
        return $this->name ?: '+'.$this->phone;
    }
}
