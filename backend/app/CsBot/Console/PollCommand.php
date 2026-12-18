<?php

namespace App\CsBot\Console;

use App\CsBot\Poller;
use App\CsBot\Tebar\TebarError;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class PollCommand extends Command
{
    protected $signature = 'csbot:poll';

    protected $description = 'CS Bot Pitcar: ambil komentar dan DM yang belum dibalas dari Tebar';

    public function handle(Poller $poller): int
    {
        try {
            $found = $poller->run();
        } catch (TebarError $e) {
            // The next run, two minutes from now, tries again; nothing is lost.
            Log::warning('csbot.poll_failed', ['error' => $e->getMessage()]);
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info($found === null
            ? 'CS Bot mati atau kunci Tebar belum diisi; tidak ada yang diambil.'
            : 'Baru: '.$found['comments'].' komentar, '.$found['dms'].' DM.');

        return self::SUCCESS;
    }
}
