<?php

namespace App\CsBot\Brain;

use App\CsBot\Models\Inbound;
use App\CsBot\Models\Reply;
use App\CsBot\Settings;

/**
 * Reads one message and says what the bot would do with it. It stores nothing
 * and sends nothing, so the live bot and the try-out in Sokasistem share it:
 * what a person sees in the try-out is what a customer would get.
 */
class Decider
{
    private const HANDOFF_CATEGORIES = ['harga_booking', 'komplain'];

    public function __construct(private Claude $claude, private Prompt $prompt, private ReplyGuard $guard) {}

    public function configured(): bool
    {
        return $this->claude->configured();
    }

    /**
     * @param  list<array{from: string, text: string}>  $history  earlier DM messages, oldest first
     * @param  ?string  $style  a style being tried out before it is saved
     * @return array{action: string, decision: array<string, mixed>, usage: array<string, int>, read: array{target: ?string, tone: ?string}}
     *                                                                                                                                       decision holds category, model, reason, confidence, text, and "handoff" (why it goes to a person)
     *
     * @throws \Throwable when the API is down: the caller decides whether to retry
     */
    public function decide(Inbound $inbound, string $text, array $history = [], ?string $style = null): array
    {
        $branch = $inbound->branch;
        $system = $this->prompt->system($branch, $style);
        $messages = $this->prompt->messages($inbound, $text, $history);

        $triageModel = Settings::model('triage');
        $triage = $this->claude->decide($system, $messages, $this->prompt->triageTool(), $triageModel, 500);
        $usage = $triage['usage'];
        $category = $triage['input']['kategori'] ?? null;
        $why = is_string($triage['input']['alasan'] ?? null) ? $triage['input']['alasan'] : null;
        $read = ['target' => $triage['input']['ditujukan_ke'] ?? null, 'tone' => $triage['input']['nada'] ?? null];
        $base = ['category' => $category, 'model' => $triageModel];
        // $usage is read when the result is built, after the answer call has been added to it.
        $out = function (string $action, array $decision, ?string $words = null) use (&$usage, $read, $inbound) {
            return [
                'action' => $action,
                'decision' => $action === Reply::OPER ? [...$decision, 'text' => $this->handoffText($inbound, $words)] : $decision,
                'usage' => $usage,
                'read' => $read,
            ];
        };

        if ($triage['refused'] || ! in_array($category, Prompt::CATEGORIES, true)) {
            return $out(Reply::OPER, ['reason' => 'Triase tidak memberi kategori yang bisa dipakai.', 'handoff' => 'tidak_yakin', ...$base]);
        }

        // A joke about the post, or between commenters, is neither a grievance nor a price question,
        // even when it names a service: it gets a light answer, not a handoff.
        if (in_array($category, self::HANDOFF_CATEGORIES, true) && $read['tone'] === 'bercanda' && in_array($read['target'], ['orang_lain', 'konten'], true)) {
            $category = 'ringan';
            $base['category'] = $category;
        }

        if ($category === 'spam') {
            $hide = $inbound->isComment() && filter_var($triage['input']['sembunyikan'] ?? false, FILTER_VALIDATE_BOOLEAN);

            return $out($hide ? Reply::SEMBUNYIKAN : Reply::ABAIKAN, ['reason' => $why, ...$base]);
        }

        if (in_array($category, self::HANDOFF_CATEGORIES, true)) {
            return $out(Reply::OPER, ['reason' => $why, 'handoff' => $category, ...$base], $this->words($triage['input']['balasan_oper'] ?? null));
        }

        $model = Settings::model($category === 'teknis' ? 'technical' : 'answer');
        $answer = $this->claude->decide($system, $messages, $this->prompt->answerTool(), $model, 800);
        $usage = array_map(fn (string $key) => $usage[$key] + ($answer['usage'][$key] ?? 0), array_combine(array_keys($usage), array_keys($usage)));
        $input = $answer['input'] ?? [];
        $action = $input['aksi'] ?? null;
        $words = $this->words($input['teks'] ?? null);
        $confidence = is_numeric($input['yakin'] ?? null) ? max(0.0, min(1.0, (float) $input['yakin'])) : 0.0;
        $base = ['category' => $category, 'model' => $model, 'confidence' => $confidence, 'reason' => is_string($input['alasan'] ?? null) ? $input['alasan'] : $why];

        if ($answer['refused'] || ! in_array($action, Prompt::ACTIONS, true)) {
            return $out(Reply::OPER, ['handoff' => 'tidak_yakin', ...$base, 'reason' => 'AI tidak memberi keputusan yang bisa dipakai.']);
        }

        if ($action === 'abaikan') {
            return $out(Reply::ABAIKAN, $base);
        }

        if ($action === 'oper_ke_cs') {
            return $out(Reply::OPER, ['handoff' => 'tidak_yakin', ...$base], $words);
        }

        $sure = $confidence >= Settings::minConfidence();
        $reply = $sure ? $this->guard->clean((string) $words, $inbound->kind, $branch, $inbound->platform) : null;

        if ($reply === null) {
            if ($sure) {
                $base['reason'] = 'Balasan AI ditahan: kosong, atau berisi tautan, nomor, atau harga yang tidak ada di Knowledge. '.$base['reason'];
            }

            // The words were meant as an answer, so they are not reused as the handoff sentence.
            return $out(Reply::OPER, ['handoff' => 'tidak_yakin', ...$base]);
        }

        return $out(Reply::BALAS, ['text' => $reply, ...$base]);
    }

    /**
     * What the customer reads when the message goes to a person: the model's own
     * sentence when it passes the same fact check as an answer, else the fixed one.
     */
    private function handoffText(Inbound $inbound, ?string $words): string
    {
        $limit = ReplyGuard::limit($inbound->kind, $inbound->platform);
        $own = $words === null ? null : $this->guard->clean($words, $inbound->kind, $inbound->branch, $inbound->platform);

        return $own ?? $this->guard->format((string) config('csbot.templates.'.$inbound->kind), $limit);
    }

    private function words(mixed $text): ?string
    {
        return is_string($text) && trim($text) !== '' ? trim($text) : null;
    }
}
