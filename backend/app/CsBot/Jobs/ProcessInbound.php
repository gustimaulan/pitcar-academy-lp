<?php

namespace App\CsBot\Jobs;

use App\CsBot\Models\Inbound;
use App\CsBot\Responder;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/** One comment or DM, some minutes after it arrived. The policy itself is in Responder. */
class ProcessInbound implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 120;

    public function __construct(public int $inboundId) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(Responder $responder): void
    {
        $inbound = Inbound::find($this->inboundId);

        if ($inbound !== null) {
            $responder->handle($inbound);
        }
    }

    /** Claude or Tebar kept failing: the branch's CS takes the message rather than the customer being left unanswered. */
    public function failed(?Throwable $e): void
    {
        Log::error('csbot.job_failed', ['inbound' => $this->inboundId, 'error' => $e ? $e::class.': '.str($e->getMessage())->limit(300) : null]);

        $inbound = Inbound::find($this->inboundId);

        if ($inbound !== null && $inbound->status === Inbound::PENDING) {
            app(Responder::class)->giveUp($inbound, $e ? str($e->getMessage())->limit(200)->toString() : 'tidak diketahui');
        }
    }
}
