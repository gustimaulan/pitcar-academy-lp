<?php

namespace Tests\Feature\CsBot;

use App\CsBot\Brain\ReplyGuard;
use App\CsBot\Models\Branch;

class KnowledgeCommandTest extends CsBotTestCase
{
    public function test_it_fills_what_is_empty_and_leaves_the_team_s_text_alone(): void
    {
        $written = $this->branch->knowledge; // slug purbalingga, filled in by the team
        $tegal = Branch::create(['name' => 'Pitcar Tegal', 'slug' => 'tegal', 'tebar_profile_id' => 'tegal']);
        // Made in the panel with a name of its own: found by its workspace's External ID.
        $pwt = Branch::create(['name' => 'purwokerto', 'slug' => 'pwt', 'tebar_profile_id' => 'Purwokerto', 'cs_whatsapp' => '6281200000009']);
        $other = Branch::create(['name' => 'Pitcar Bandung', 'slug' => 'bandung', 'tebar_profile_id' => 'bandung']);

        $this->artisan('csbot:knowledge')
            ->expectsOutputToContain('Pitcar Tegal: Knowledge dan nomor WA CS diisi.')
            ->expectsOutputToContain('Pitcar Purbalingga: sudah terisi, tidak diubah.')
            ->expectsOutputToContain('Pitcar Bandung: tidak ada teks awal')
            ->assertSuccessful();

        $this->assertSame($written, $this->branch->refresh()->knowledge);
        $this->assertSame('6281200000001', $this->branch->cs_whatsapp);

        $this->assertStringContainsString('Jl. Dr. Cipto Mangunkusumo No. 179', $tegal->refresh()->knowledge);
        $this->assertSame('6285738340334', $tegal->cs_whatsapp);
        $this->assertFalse($tegal->is_active);
        $this->assertSame(Branch::DRAFT, $tegal->mode);

        $this->assertStringContainsString('Jl. Pancurawis No. 14', $pwt->refresh()->knowledge);
        $this->assertSame('6281200000009', $pwt->cs_whatsapp);

        $this->assertNull($other->refresh()->knowledge);
    }

    public function test_every_starting_text_passes_the_reply_guard_with_its_own_number(): void
    {
        foreach (glob(resource_path('csbot/knowledge/*.txt')) as $file) {
            $slug = basename($file, '.txt');
            Branch::where('slug', $slug)->delete();
            $branch = Branch::create(['name' => $slug, 'slug' => $slug, 'tebar_profile_id' => $slug]);
            $this->artisan('csbot:knowledge');
            $branch->refresh();

            $this->assertNotEmpty($branch->knowledge, $slug);
            $this->assertStringContainsString('08.00 sampai 17.00', $branch->knowledge, $slug);
            $this->assertNotNull(
                (new ReplyGuard)->clean('Bisa kak, chat admin di https://wa.me/'.$branch->cs_whatsapp.' ya', 'comment', $branch),
                $slug,
            );
        }

        $this->assertCount(8, glob(resource_path('csbot/knowledge/*.txt')));
    }
}
