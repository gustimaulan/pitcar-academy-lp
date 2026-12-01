<?php

namespace App\Jobs;

use App\Models\WaConversation;
use App\Models\WaMessage;
use App\Services\WhatsAppAi\Agent;
use App\Services\WhatsAppAi\Handoff;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Queued once per inbound message, delayed by the debounce time. Only the job
 * of the newest pending message does the work (see Agent), so a customer who
 * sends five short lines in a row gets one answer.
 */
class ReplyToWhatsApp implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 120;

    public function __construct(public int $conversationId, public int $messageId) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(Agent $agent): void
    {
        $agent->respond($this->conversationId, $this->messageId);
    }

    /** Out of attempts (Claude or kirimdev kept failing): the team takes over rather than the customer being left unanswered. */
    public function failed(?Throwable $e): void
    {
        Log::error('wa_ai.job_failed', ['conversation' => $this->conversationId, 'error' => $e ? $e::class.': '.str($e->getMessage())->limit(300) : null]);

        $conversation = WaConversation::find($this->conversationId);

        if ($conversation === null) {
            return;
        }

        $pending = WaMessage::where('wa_conversation_id', $conversation->id)->where('direction', WaMessage::IN)->whereNull('processed_at');
        $text = (string) $pending->clone()->pluck('body')->implode(' ');
        $pending->update(['processed_at' => now()]);

        app(Handoff::class)->perform($conversation, 'ai_error', 'AI gagal membalas ('.($e ? str($e->getMessage())->limit(120) : 'tidak diketahui').'). Pelanggan menulis: '.str($text)->squish()->limit(200));
    }
}
