<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One automatic message to a buyer who left an order unpaid: one row per order, step and channel. */
class OrderFollowUp extends Model
{
    public const STEP_1H = '1h';

    public const STEP_1D = '1d';

    public const STEPS = [self::STEP_1H, self::STEP_1D];

    /** A send the team started from the order list; the rest of the step names the batch. */
    public const BULK_PREFIX = 'bulk-';

    public const CHANNELS = ['email', 'whatsapp'];

    protected $fillable = ['order_id', 'step', 'channel', 'status', 'voucher_id', 'attempts', 'external_id', 'error', 'sent_at'];

    protected function casts(): array
    {
        return ['sent_at' => 'datetime', 'attempts' => 'integer'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function voucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class);
    }

    public function isBulk(): bool
    {
        return str_starts_with($this->step, self::BULK_PREFIX);
    }

    /** "1 jam", "1 hari", or "Massal 1 Des" for a send started from the order list. */
    public function stepLabel(): string
    {
        return match (true) {
            $this->step === self::STEP_1H => '1 jam',
            $this->step === self::STEP_1D => '1 hari',
            $this->isBulk() => 'Massal '.$this->created_at?->timezone(config('app.display_timezone'))->locale('id')->translatedFormat('j M'),
            default => $this->step,
        };
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            'sent' => 'terkirim',
            'queued' => 'menunggu coba ulang',
            'sending' => 'mengirim',
            'failed' => 'gagal',
            'skipped' => 'dilewati',
            default => $this->status,
        };
    }
}
