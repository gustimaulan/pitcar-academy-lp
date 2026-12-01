<?php

namespace App\Jobs;

use App\Services\Lms\UnpaidFollowUps;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Sends one bulk follow-up batch queued from the order list. Runs once: a
 * message that fails softly stays queued and the five-minute follow-up run
 * retries it, so a crash here never sends anything twice.
 */
class SendBulkFollowUps implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public readonly string $step) {}

    public function handle(UnpaidFollowUps $followUps): void
    {
        $followUps->sendBatch($this->step);
    }
}
