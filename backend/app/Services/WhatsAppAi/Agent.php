<?php

namespace App\Services\WhatsAppAi;

use App\Models\WaConversation;
use App\Models\WaMessage;
use App\Services\Ai\Claude;
use App\Services\Ai\Reply;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Decides what to do with the customer's pending messages: stay silent, ask for
 * text, hand off, or answer. Called by ReplyToWhatsApp once the debounce wait
 * is over. The order of the checks is the policy; each skip is logged with its
 * reason so "why did the AI not answer?" has an answer.
 */
class Agent
{
    private const HISTORY = 20;

    private const MEDIA_NOTICE = 'Maaf kak, saya belum bisa membuka gambar, pesan suara, atau dokumen di chat ini. Boleh pertanyaannya ditulis saja? Kalau mau dibantu langsung oleh tim kami, ketik "minta CS" ya.';

    // A sticker or a location pin is not a question; nothing to answer or hand off.
    private const IGNORED_TYPES = ['sticker', 'reaction'];

    public function __construct(
        private Claude $claude,
        private PromptBuilder $prompt,
        private ReplyGuard $guard,
        private Sender $sender,
        private Handoff $handoff,
    ) {}

    /** @throws SendFailedTemporarily when kirimdev is down; the job runs again and resends the stored reply. */
    public function respond(int $conversationId, int $triggerMessageId): void
    {
        $lock = Cache::lock('wa-ai:'.$conversationId, 120);

        // Another worker is on this chat; it will see the same pending messages.
        if (! $lock->get()) {
            Log::info('wa_ai.skip', ['conversation' => $conversationId, 'reason' => 'locked']);

            return;
        }

        try {
            $conversation = WaConversation::find($conversationId);

            if ($conversation !== null) {
                $this->run($conversation, $triggerMessageId);
            }
        } finally {
            $lock->release();
        }
    }

    private function run(WaConversation $conversation, int $triggerId): void
    {
        // A reply that was written but not delivered (kirimdev outage) goes out first, unchanged.
        // The messages it answers are already processed, so what is pending below is new.
        $conversation->messages()->where('direction', WaMessage::OUT)->where('status', WaMessage::QUEUED)
            ->whereIn('sender', [WaMessage::AI, WaMessage::SYSTEM])->get()
            ->each(fn (WaMessage $message) => $this->sender->deliver($message));

        $pending = $conversation->messages()->where('direction', WaMessage::IN)->whereNull('processed_at')->get();

        if ($pending->isEmpty()) {
            return;
        }

        // Debounce: every inbound message queued its own job. Only the job of the newest pending message answers.
        if ($pending->max('id') !== $triggerId) {
            Log::info('wa_ai.skip', ['conversation' => $conversation->id, 'reason' => 'newer_message_pending']);

            return;
        }

        if ($reason = $this->skipReason($conversation)) {
            Log::info('wa_ai.skip', ['conversation' => $conversation->id, 'reason' => $reason]);
            $this->markProcessed($pending);

            return;
        }

        $answerable = $pending->reject(fn (WaMessage $m) => in_array($m->type, self::IGNORED_TYPES, true));

        if ($answerable->isEmpty()) {
            $this->markProcessed($pending);

            return;
        }

        if ($answerable->every(fn (WaMessage $m) => ! $m->isText() || blank($m->body))) {
            $this->mediaOnly($conversation, $pending);

            return;
        }

        $text = $answerable->filter(fn (WaMessage $m) => $m->isText())->pluck('body')->implode("\n");

        if ($reason = HandoffTriggers::match($text)) {
            $this->markProcessed($pending);
            $this->handoff->perform($conversation, $reason, 'Pelanggan menulis: '.str($text)->squish()->limit(300));

            return;
        }

        if ($limit = $this->costLimit($conversation)) {
            $this->markProcessed($pending);
            Log::warning('wa_ai.cost_limit', ['conversation' => $conversation->id, 'limit' => $limit]);
            $this->handoff->perform($conversation, 'batas_ai', 'Batas AI tercapai ('.$limit.'). Pelanggan menulis: '.str($text)->squish()->limit(200));

            return;
        }

        if (! $this->claude->configured()) {
            $this->markProcessed($pending);
            $this->handoff->perform($conversation, 'ai_error', 'ANTHROPIC_API_KEY belum diisi. Pelanggan menulis: '.str($text)->squish()->limit(200));

            return;
        }

        $this->answer($conversation, $pending);
    }

    private function skipReason(WaConversation $conversation): ?string
    {
        return match (true) {
            ! Settings::enabled() => 'disabled',
            $conversation->isHandedOff() => 'handed_off',
            $conversation->isPaused() => 'paused',
            $conversation->humanRepliedWithin(Settings::humanSilenceHours()) => 'human_replied',
            ! $conversation->windowOpen() => 'window_closed',
            default => null,
        };
    }

    /** Only images, voice notes, documents and the like: ask once for text, hand off if they keep sending them. */
    private function mediaOnly(WaConversation $conversation, Collection $pending): void
    {
        $this->markProcessed($pending);

        if ($conversation->media_notice_at !== null && $conversation->media_notice_at->gt(now()->subHours(12))) {
            $this->handoff->perform($conversation, 'media', 'Pelanggan mengirim '.$pending->pluck('body')->filter()->implode(', ').' lagi setelah diminta menulis.');

            return;
        }

        $conversation->forceFill(['media_notice_at' => now()])->save();
        $this->sender->deliver($this->sender->queue($conversation, self::MEDIA_NOTICE, WaMessage::SYSTEM, 'media_notice'));
    }

    private function answer(WaConversation $conversation, Collection $pending): void
    {
        $messages = $this->history($conversation);

        if ($messages === [] || end($messages)['role'] !== 'user') {
            $this->markProcessed($pending);

            return;
        }

        // An API failure throws out of here on purpose: the pending messages stay pending and the job retries.
        $result = $this->claude->decide($this->prompt->system($conversation->name), $messages, $this->prompt->tool(), Settings::model());
        $reply = $result['reply'];
        $usage = ['model' => Settings::model() ?: (string) config('services.anthropic.model'), ...$reply->usage()];
        $decision = $this->decision($result['input'], $reply);

        $this->markProcessed($pending);

        if ($decision['handoff']) {
            $this->handoff->perform($conversation, $decision['reason'], $decision['summary'], $usage);

            return;
        }

        $text = $this->guard->clean($decision['reply'], $this->prompt);

        if ($text === null) {
            Log::warning('wa_ai.reply_rejected', ['conversation' => $conversation->id, 'chars' => mb_strlen($decision['reply'])]);
            $this->handoff->perform($conversation, 'tidak_yakin', 'Balasan AI kosong atau berisi tautan yang tidak dikenal, jadi tidak dikirim. Pelanggan menulis: '.str($pending->pluck('body')->implode(' '))->squish()->limit(200), $usage);

            return;
        }

        $out = $this->sender->queue($conversation, $text, WaMessage::AI, $decision['intent'], $usage);
        $this->sender->deliver($out);
    }

    /**
     * What Claude's tool call means. Anything unusable becomes a handoff: a
     * confused AI must never improvise to a customer.
     *
     * @param  ?array<string, mixed>  $input
     * @return array{handoff: bool, reason: string, summary: ?string, reply: string, intent: string}
     */
    private function decision(?array $input, Reply $reply): array
    {
        if ($input === null || $reply->refused()) {
            return ['handoff' => true, 'reason' => 'tidak_yakin', 'summary' => 'AI tidak memberi keputusan yang bisa dipakai.', 'reply' => '', 'intent' => 'lainnya'];
        }

        $reasons = PromptBuilder::REASONS;
        $handoff = filter_var($input['handoff'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $reply_text = is_string($input['reply_text'] ?? null) ? trim($input['reply_text']) : '';
        $reason = in_array($input['handoff_reason'] ?? null, $reasons, true) ? $input['handoff_reason'] : 'lainnya';
        $summary = is_string($input['summary'] ?? null) && trim($input['summary']) !== '' ? trim($input['summary']) : null;

        if (! $handoff && $reply_text === '') {
            return ['handoff' => true, 'reason' => 'tidak_yakin', 'summary' => 'AI tidak menulis balasan.', 'reply' => '', 'intent' => 'lainnya'];
        }

        return [
            'handoff' => $handoff,
            'reason' => $reason,
            'summary' => $summary,
            'reply' => $reply_text,
            'intent' => in_array($input['intent'] ?? null, PromptBuilder::INTENTS, true) ? $input['intent'] : 'lainnya',
        ];
    }

    /**
     * The last 20 messages as Claude's turns. Our own earlier messages are
     * "assistant", the team's too (marked), consecutive turns are merged.
     *
     * @return list<array{role: string, content: string}>
     */
    private function history(WaConversation $conversation): array
    {
        $rows = $conversation->messages()->whereIn('sender', [WaMessage::CUSTOMER, WaMessage::AI, WaMessage::TEAM])
            ->reorder()->orderByDesc('sent_at')->orderByDesc('id')->limit(self::HISTORY)->get()->reverse();

        $turns = [];

        foreach ($rows as $row) {
            $role = $row->sender === WaMessage::CUSTOMER ? 'user' : 'assistant';
            $content = trim((string) $row->body) !== '' ? trim((string) $row->body) : '[pesan kosong]';

            if ($row->sender === WaMessage::TEAM) {
                $content = '[dibalas tim Pitcar] '.$content;
            }

            if ($turns !== [] && end($turns)['role'] === $role) {
                $turns[array_key_last($turns)]['content'] .= "\n".$content;
            } else {
                $turns[] = ['role' => $role, 'content' => $content];
            }
        }

        // A conversation must open with the customer.
        while ($turns !== [] && $turns[0]['role'] !== 'user') {
            array_shift($turns);
        }

        return $turns;
    }

    private function costLimit(WaConversation $conversation): ?string
    {
        $perDay = Settings::maxRepliesPerDay();
        $perHour = Settings::maxRepliesPerNumberPerHour();

        $spent = fn () => WaMessage::query()->where('direction', WaMessage::OUT)
            ->where(fn ($q) => $q->where('input_tokens', '>', 0)->orWhere('cache_read_tokens', '>', 0)->orWhere('cache_write_tokens', '>', 0));

        if ($perDay > 0) {
            $start = CarbonImmutable::now(config('app.display_timezone'))->startOfDay()->utc();

            if ($spent()->where('created_at', '>=', $start)->count() >= $perDay) {
                return 'maks. '.$perDay.' balasan AI per hari';
            }
        }

        if ($perHour > 0 && $spent()->where('wa_conversation_id', $conversation->id)->where('created_at', '>=', now()->subHour())->count() >= $perHour) {
            return 'maks. '.$perHour.' balasan AI per jam untuk nomor ini';
        }

        return null;
    }

    private function markProcessed(Collection $messages): void
    {
        WaMessage::whereIn('id', $messages->pluck('id'))->update(['processed_at' => now()]);
    }
}
