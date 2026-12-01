<?php

namespace App\Services\WhatsAppAi;

use App\Enums\CourseStatus;
use App\Models\Course;

/**
 * The last check before a model-written text reaches a customer: WhatsApp
 * formatting, no long dashes, a length cap, and only links we know. A link the
 * model invented is worse than no answer, so it makes the caller hand off.
 */
class ReplyGuard
{
    public const MAX_CHARS = 1200;

    /** Plain WhatsApp text, or null when the text must not be sent. */
    public function clean(string $text, PromptBuilder $prompt): ?string
    {
        $text = $this->format($text);

        if ($text === '' || ! $this->linksAllowed($text, $prompt)) {
            return null;
        }

        return $text;
    }

    public function format(string $text): string
    {
        // Long dashes: a range between digits keeps a plain hyphen, anything else becomes a comma.
        $text = preg_replace('/(?<=\d)\s*[—–]\s*(?=\d)/u', '-', $text) ?? $text;
        $text = preg_replace('/\s*[—–]\s*/u', ', ', $text) ?? $text;

        // Markdown to WhatsApp: no headings, **bold** to *bold*, no code fences.
        $text = preg_replace('/^\s{0,3}#{1,6}\s+/mu', '', $text) ?? $text;
        $text = preg_replace('/\*\*(.+?)\*\*/su', '*$1*', $text) ?? $text;
        $text = preg_replace('/__(.+?)__/su', '_$1_', $text) ?? $text;
        $text = str_replace(['```', '`'], '', $text);
        $text = preg_replace('/\[([^\]]+)\]\((https?:\/\/[^)\s]+)\)/u', '$1: $2', $text) ?? $text;

        $text = preg_replace("/[ \t]+\n/", "\n", $text) ?? $text;
        $text = trim(preg_replace("/\n{3,}/", "\n\n", $text) ?? $text);

        if (mb_strlen($text) > self::MAX_CHARS) {
            $cut = mb_substr($text, 0, self::MAX_CHARS);
            $at = max((int) mb_strrpos($cut, "\n"), (int) mb_strrpos($cut, '. '));
            $text = rtrim($at > self::MAX_CHARS / 2 ? mb_substr($cut, 0, $at + 1) : $cut);
        }

        return $text;
    }

    /** Every URL must be our own site: the checkout of a published class (optionally with a public voucher), or the class list. */
    public function linksAllowed(string $text, PromptBuilder $prompt): bool
    {
        if (! preg_match_all('~https?://[^\s<>"\')\]]+~iu', $text, $found)) {
            return true;
        }

        $site = parse_url((string) config('lms.frontend_url'));
        $slugs = null;
        $codes = null;

        foreach ($found[0] as $url) {
            $url = rtrim($url, '.,;:!?');
            $parts = parse_url($url);

            if (! $parts || strcasecmp($parts['host'] ?? '', $site['host'] ?? '-') !== 0) {
                return false;
            }

            $path = rtrim($parts['path'] ?? '/', '/');

            if (in_array($path, ['', '/kelas-online'], true) && empty($parts['query'])) {
                continue;
            }

            if ($path !== '/checkout') {
                return false;
            }

            parse_str($parts['query'] ?? '', $query);
            $slugs ??= Course::where('status', CourseStatus::Published)->pluck('slug')->all();
            $codes ??= array_map(fn ($v) => $v->code, $prompt->publicVouchers());

            if (! in_array($query['kelas'] ?? null, $slugs, true)) {
                return false;
            }

            if (isset($query['voucher']) && ! in_array(mb_strtoupper((string) $query['voucher']), $codes, true)) {
                return false;
            }

            if (array_diff(array_keys($query), ['kelas', 'voucher']) !== []) {
                return false;
            }
        }

        return true;
    }
}
