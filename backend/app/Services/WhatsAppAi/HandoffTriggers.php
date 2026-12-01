<?php

namespace App\Services\WhatsAppAi;

/**
 * Words that always mean "a person should take over", checked before Claude is
 * asked. Cheaper, and it cannot be talked out of it. Deliberately narrow: the
 * model still judges everything these patterns do not catch.
 */
class HandoffTriggers
{
    private const PATTERNS = [
        'refund' => '/\b(refund|refound|pengembalian dana|uang\s+(saya\s+|ku\s+)?(kembali|balik)|kembalikan\s+uang|batalkan\s+(pesanan|order)|cancel\s+(pesanan|order))\b/iu',
        'komplain' => '/\b(komplain|complain|kecewa|mengecewakan|penipuan|penipu|menipu|scam|laporkan|melaporkan)\b/iu',
        'pembayaran_bermasalah' => '/\b(sudah|udah|telah|sdh)\s+(bayar|transfer|membayar|lunas)\b.{0,60}\b(belum|tidak|gak|ga|nggak|tak|blm)\b/iu',
        'minta_cs' => '/\b(cs|customer\s*service|human|operator|petugas)\b|\b(minta|mau|ingin|tolong|bisa)\b.{0,25}\b(admin|manusia|staf|staff|konsultan)\b|\b(bicara|ngobrol|telepon|telpon|(di)?hubungi|hubungkan|sambungkan)\b.{0,25}\b(admin|manusia|orang|tim|staf|staff|konsultan)\b/iu',
    ];

    /** The handoff reason, or null when nothing in the text asks for a person. */
    public static function match(string $text): ?string
    {
        foreach (self::PATTERNS as $reason => $pattern) {
            if (preg_match($pattern, $text)) {
                return $reason;
            }
        }

        return null;
    }
}
