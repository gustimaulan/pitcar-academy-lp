<?php

namespace App\CsBot\Console;

use App\CsBot\Models\Branch;
use Illuminate\Console\Command;

/**
 * Gives each branch a starting Knowledge and CS number, from resources/csbot/knowledge.
 * Only what is still empty is filled: the panel is where the team keeps these, and their text wins.
 */
class KnowledgeCommand extends Command
{
    /** Branch key (its slug, or its Tebar External ID) => the branch CS WhatsApp number. */
    private const CS_WHATSAPP = [
        'utama' => '6285866224051',
        'purwokerto' => '6285647679267',
        'purbalingga' => '6285859056857',
        'batam' => '6282372437408',
        'tegal' => '6285738340334',
        'cilacap' => '6282180888106',
        'accessories' => '6288971343478',
        'yogyakarta' => '6285866224051', // no number of its own on record: the central line
    ];

    protected $signature = 'csbot:knowledge';

    protected $description = 'CS Bot Pitcar: isi Knowledge dan nomor WA CS awal untuk cabang yang masih kosong';

    public function handle(): int
    {
        foreach (Branch::orderBy('name')->get() as $branch) {
            $key = $this->key($branch);

            if ($key === null) {
                $this->line($branch->name.': tidak ada teks awal untuk cabang ini, dilewati.');

                continue;
            }

            $filled = [];

            if (blank($branch->knowledge)) {
                $branch->knowledge = trim(file_get_contents($this->path($key)));
                $filled[] = 'Knowledge';
            }

            if (blank($branch->cs_whatsapp)) {
                $branch->cs_whatsapp = self::CS_WHATSAPP[$key];
                $filled[] = 'nomor WA CS';
            }

            $branch->save();
            $this->line($branch->name.': '.($filled ? implode(' dan ', $filled).' diisi.' : 'sudah terisi, tidak diubah.'));
        }

        return self::SUCCESS;
    }

    private function key(Branch $branch): ?string
    {
        foreach ([$branch->slug, $branch->tebar_profile_id] as $candidate) {
            $candidate = strtolower(trim((string) $candidate));

            if (isset(self::CS_WHATSAPP[$candidate]) && is_file($this->path($candidate))) {
                return $candidate;
            }
        }

        return null;
    }

    private function path(string $key): string
    {
        return resource_path('csbot/knowledge/'.$key.'.txt');
    }
}
