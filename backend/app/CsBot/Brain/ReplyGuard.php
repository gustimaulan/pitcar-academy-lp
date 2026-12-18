<?php

namespace App\CsBot\Brain;

use App\CsBot\Models\Branch;
use App\CsBot\Models\Inbound;

/**
 * The last check before a model-written text is shown to the public. It
 * tidies the text, and it refuses any link, phone number or rupiah amount
 * that is not in the branch's Knowledge: an invented price in public is
 * worse than a late answer, so a refusal makes the caller hand off.
 */
class ReplyGuard
{
    public const MAX_COMMENT = 2200;

    public const MAX_DM = 1000;

    // TikTok cuts a comment off at 150 characters.
    public const MAX_TIKTOK_COMMENT = 150;

    /** Text ready to send, or null when it must not be sent. */
    public function clean(string $text, string $kind, Branch $branch, ?string $platform = null): ?string
    {
        $text = $this->format($text, self::limit($kind, $platform));

        return $text === '' || ! $this->factsKnown($text, $branch) ? null : $text;
    }

    public static function limit(string $kind, ?string $platform = null): int
    {
        return match (true) {
            $kind !== Inbound::COMMENT => self::MAX_DM,
            $platform === 'tiktok' => self::MAX_TIKTOK_COMMENT,
            default => self::MAX_COMMENT,
        };
    }

    public function format(string $text, int $max): string
    {
        // Long dashes: a range between digits keeps a plain hyphen, anything else becomes a comma.
        $text = preg_replace('/(?<=\d)\s*[—–]\s*(?=\d)/u', '-', $text) ?? $text;
        $text = preg_replace('/\s*[—–]\s*/u', ', ', $text) ?? $text;

        // Instagram and Messenger show markdown as typed, so it goes.
        $text = preg_replace('/^\s{0,3}#{1,6}\s+/mu', '', $text) ?? $text;
        $text = preg_replace('/\[([^\]]+)\]\((https?:\/\/[^)\s]+)\)/u', '$1: $2', $text) ?? $text;
        $text = preg_replace('/\*\*(.+?)\*\*/su', '$1', $text) ?? $text;
        $text = preg_replace('/__(.+?)__/su', '$1', $text) ?? $text;
        $text = str_replace(['```', '`'], '', $text);

        $text = preg_replace("/[ \t]+\n/", "\n", $text) ?? $text;
        $text = trim(preg_replace("/\n{3,}/", "\n\n", $text) ?? $text);

        if (mb_strlen($text) > $max) {
            $cut = mb_substr($text, 0, $max);
            $at = max((int) mb_strrpos($cut, "\n"), (int) mb_strrpos($cut, '. '));
            $text = rtrim($at > $max / 2 ? mb_substr($cut, 0, $at + 1) : $cut);
        }

        return $text;
    }

    public function factsKnown(string $text, Branch $branch): bool
    {
        $knowledge = mb_strtolower((string) $branch->knowledge.' '.$branch->cs_whatsapp);

        // Links, with or without a scheme (wa.me/..., pitcar.co.id).
        preg_match_all('~(?:https?://|www\.)[^\s<>"\')\]]+|\b[a-z0-9-]+(?:\.[a-z0-9-]+)*\.(?:com|id|co|me|net|org|app|link|ly)(?:/[^\s<>"\')\]]*)?~iu', $text, $links);

        foreach ($links[0] as $link) {
            if (! str_contains($knowledge, mb_strtolower(rtrim($link, '.,;:!?/')))) {
                return false;
            }
        }

        $digits = preg_replace('/\D+/', '', $knowledge) ?? '';

        // Phone numbers: nine digits or more, however they are spaced.
        preg_match_all('/(?:\+?\d[\d\s().-]{7,}\d)/u', $text, $phones);

        foreach ($phones[0] as $phone) {
            $number = preg_replace('/\D+/', '', $phone) ?? '';

            if (strlen($number) >= 9 && ! str_contains($digits, ltrim($number, '0'))) {
                return false;
            }
        }

        // Money: "Rp150.000", "150 ribu", "1,5 juta", "150rb", "150k".
        preg_match_all('/rp\.?\s?\d[\d.,]*|\d[\d.,]*\s?(?:ribu|rb|juta|jt|k)\b/iu', $text, $amounts);
        $flat = preg_replace('/[\s.]+/', '', $knowledge) ?? '';

        foreach ($amounts[0] as $amount) {
            if (! str_contains($flat, preg_replace('/[\s.]+/', '', mb_strtolower($amount)) ?? '')) {
                return false;
            }
        }

        return true;
    }
}
