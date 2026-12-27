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

    private const PHONE = '/(?:\+?\d[\d\s().-]{7,}\d)/u';

    private const MONEY = '/rp\.?\s?\d[\d.,]*|\d[\d.,]*\s?(?:ribu|rb|juta|jt|k)\b/iu';

    private const BARE_PRICE = '/\b(?:mulai|harga|cuma|kisaran|sekitar|dari|hanya)\s?(\d{2,3})(?![\d.,]?\d)(?!\s?(?:ribu|rb|juta|jt|k\b|cc|km|%|inci|pintu|jam|menit|hari|tahun|bulan|unit))\b/iu';

    /**
     * Money on the catalog path: the unit is part of the amount ("Rp350 juta" is not
     * "Rp350 ribu"), bare amounts ("250.000", "250000", "IDR 250.000") count too, and
     * so does the "-an" of an estimate ("250 ribuan", "200-an ribu", "250.000an").
     * Bare numbers end at the last digit, not at a word boundary, so letters after them do not hide them.
     */
    private const CATALOG_MONEY = '/(?:rp|idr)\.?\s?\d[\d.,]*(?:-?an)?(?:\s?(?:ribu|rb|juta|jt|k)(?:-?an)?\b)?|\d[\d.,]*(?:-?an)?\s?(?:ribu|rb|juta|jt|k)(?:-?an)?\b|\d[\d.,]*-?an\b|\b\d{1,3}(?:\.\d{3})+(?!\d)|\b\d{4,8}(?!\d)(?!\s?(?:cc|km|%))/iu';

    /**
     * Text ready to send, or null when it must not be sent.
     *
     * @param  string  $extra  facts known for this one answer only (catalog rows), checked like Knowledge
     */
    public function clean(string $text, string $kind, Branch $branch, ?string $platform = null, string $extra = ''): ?string
    {
        $text = $this->format($text, self::limit($kind, $platform));

        return $text === '' || ! $this->factsKnown($text, $branch, $extra) ? null : $text;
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

    public function factsKnown(string $text, Branch $branch, string $extra = ''): bool
    {
        $base = mb_strtolower($branch->facts().' '.$branch->cs_whatsapp);
        $extra = mb_strtolower(trim($extra));
        $knowledge = $extra === '' ? $base : $base."\n".$extra;

        // Links, with or without a scheme (wa.me/..., pitcar.co.id).
        preg_match_all('~(?:https?://|www\.)[^\s<>"\')\]]+|\b[a-z0-9-]+(?:\.[a-z0-9-]+)*\.(?:com|id|co|me|net|org|app|link|ly)(?:/[^\s<>"\')\]]*)?~iu', $text, $links);

        foreach ($links[0] as $link) {
            if (! str_contains($knowledge, mb_strtolower(rtrim($link, '.,;:!?/')))) {
                return false;
            }
        }

        $digits = preg_replace('/\D+/', '', $knowledge) ?? '';

        // Phone numbers: nine digits or more, however they are spaced.
        preg_match_all(self::PHONE, $text, $phones);

        foreach ($phones[0] as $phone) {
            $number = preg_replace('/\D+/', '', $phone) ?? '';

            if (strlen($number) >= 9 && ! str_contains($digits, ltrim($number, '0'))) {
                return false;
            }
        }

        if ($extra !== '') {
            return $this->catalogMoneyKnown($text, $base, $extra);
        }

        // Money: "Rp150.000", "150 ribu", "1,5 juta", "150rb", "150k".
        preg_match_all(self::MONEY, $text, $amounts);
        $flat = $this->flat($base);

        foreach ($amounts[0] as $amount) {
            // A trailing comma or full stop belongs to the sentence, not to the amount.
            if (! str_contains($flat, rtrim($this->flat($amount), ','))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Every amount must be, unit included, one of the forms of a found row, a number
     * printed in a row's name, or a whole amount in Knowledge. A prefix of a price
     * ("Rp35" of Rp350.000) or the same digits with another unit does not count.
     */
    private function catalogMoneyKnown(string $text, string $base, string $extra): bool
    {
        $forms = [];
        $names = [];

        foreach (explode("\n", $extra) as $line) {
            $at = mb_strrpos($line, ': ');
            $names[] = trim($at === false ? $line : mb_substr($line, 0, $at));

            foreach ($at === false ? [] : explode('|', mb_substr($line, $at + 2)) as $form) {
                $form = $this->flat($form);
                $forms[$form] = true;

                // "Rp350.000" is also written without the Rp.
                if (preg_match('/^rp(\d+)$/', $form, $plain)) {
                    $forms[$plain[1]] = true;
                }
            }
        }

        // Known phone numbers passed the check above; their digit groups are not prices.
        $text = preg_replace_callback(self::PHONE, fn (array $m) => strlen(preg_replace('/\D+/', '', $m[0]) ?? '') >= 9 ? ' ' : $m[0], $text) ?? $text;
        // Line by line, so a number ending one line never runs into the next.
        $knowledge = implode('|', array_map(fn (string $line) => $this->flat($line), explode("\n", $base)));

        preg_match_all(self::CATALOG_MONEY, $text, $amounts);
        $found = $amounts[0];

        // "mulai 250 kak" is shorthand for thousands: 250 is read as 250000 and must be a row price.
        preg_match_all(self::BARE_PRICE, $text, $bare);

        foreach ($bare[1] as $digits) {
            $found[] = $digits.'000';
        }

        foreach ($found as $raw) {
            // A car year ("Avanza 2019") is not a price; "2.000" is.
            if (preg_match('/^(19|20)\d{2}$/', trim($raw))) {
                continue;
            }

            $amount = preg_replace('/^idr/', 'rp', rtrim($this->flat($raw), ',')) ?? '';
            // "250 ribuan" says the same amount as "250 ribu".
            $amount = preg_replace('/-?an(?=ribu|rb|juta|jt|k|$)/', '', $amount) ?? $amount;

            if (isset($forms[$amount]) || $this->inNames(mb_strtolower(trim($raw)), $names) || $this->whole($knowledge, $amount)) {
                continue;
            }

            return false;
        }

        return true;
    }

    /** @param  list<string>  $names */
    private function inNames(string $raw, array $names): bool
    {
        $pattern = '/(?<![\p{L}\p{N}])'.preg_quote(preg_replace('/\s+/u', ' ', $raw) ?? $raw, '/').'(?![\p{L}\p{N}])/u';

        foreach ($names as $name) {
            if (preg_match($pattern, $name) === 1) {
                return true;
            }
        }

        return false;
    }

    private function flat(string $text): string
    {
        return preg_replace('/[\s.]+/', '', mb_strtolower($text)) ?? '';
    }

    /**
     * Found as a whole amount: a digit or decimal comma on either side means another
     * number, so "50rb" is not in "350rb" and "Rp35.000" is not in "Rp350.000".
     */
    private function whole(string $haystack, string $amount): bool
    {
        return preg_match('/(?<![\d,])'.preg_quote($amount, '/').'(?![\d,])/u', $haystack) === 1;
    }
}
