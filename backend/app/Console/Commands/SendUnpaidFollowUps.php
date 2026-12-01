<?php

namespace App\Console\Commands;

use App\Services\Lms\UnpaidFollowUps;
use Illuminate\Console\Command;

class SendUnpaidFollowUps extends Command
{
    protected $signature = 'lms:send-unpaid-follow-ups {--dry-run : List what would be sent without sending}';

    protected $description = 'Email and WhatsApp buyers who ordered a class and have not paid (1 hour and 1 day after the order)';

    public function handle(UnpaidFollowUps $followUps): int
    {
        if ($this->option('dry-run')) {
            $due = $followUps->due();
            $this->info('Akan dikirim: '.$due->count().' pesanan.');
            $due->each(fn ($d) => $this->line($d['order']->number.'  '.$d['step'].'  '.implode(',', $d['channels'])));

            return self::SUCCESS;
        }

        $sent = $followUps->run();

        if ($sent > 0) {
            $this->info("Follow-up dicoba: {$sent} pesan.");
        }

        return self::SUCCESS;
    }
}
