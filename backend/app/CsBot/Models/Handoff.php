<?php

namespace App\CsBot\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A message the bot gave to the branch's CS. Open until someone marks it done. */
class Handoff extends Model
{
    public const REASON_LABELS = [
        'harga_booking' => 'harga atau booking',
        'komplain' => 'komplain',
        'tidak_yakin' => 'bot tidak yakin jawabannya',
        'jendela_tutup' => 'jendela balas DM 24 jam sudah tertutup',
        'media' => 'mengirim gambar, video, atau suara',
        'batas_per_jam' => 'batas balasan per jam tercapai',
        'ai_error' => 'AI sedang gangguan',
        'kisaran_harga' => 'bot sudah memberi kisaran harga',
    ];

    protected $table = 'csbot_handoffs';

    protected $fillable = ['inbound_id', 'branch_id', 'reason', 'summary', 'resolved_at', 'resolved_by', 'resolved_by_name', 'wa_sent_at'];

    protected function casts(): array
    {
        return ['resolved_at' => 'datetime', 'wa_sent_at' => 'datetime'];
    }

    public function inbound(): BelongsTo
    {
        return $this->belongsTo(Inbound::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    public function reasonLabel(): string
    {
        return self::REASON_LABELS[$this->reason] ?? 'perlu bantuan';
    }
}
