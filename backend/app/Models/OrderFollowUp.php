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
