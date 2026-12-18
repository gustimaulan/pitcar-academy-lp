<?php

namespace Tests\Feature\CsBot;

use App\CsBot\Filament\Pages\CsBotSettings;
use App\CsBot\Filament\Resources\Branches\BranchResource;
use App\CsBot\Filament\Resources\Branches\Pages\CreateBranch;
use App\CsBot\Filament\Resources\Branches\Pages\EditBranch;
use App\CsBot\Filament\Resources\Inbounds\InboundResource;
use App\CsBot\Filament\Resources\Inbounds\Pages\ListInbounds;
use App\CsBot\Models\Branch;
use App\CsBot\Models\Inbound;
use App\CsBot\Responder;
use App\CsBot\Settings;
use App\Models\User;
use Livewire\Livewire;

class AdminTest extends CsBotTestCase
{
    public function test_an_admin_opens_the_three_screens(): void
    {
        $this->actingAs($this->admin());
        app(Responder::class)->handle($this->comment());

        $this->get(InboundResource::getUrl('index'))->assertOk()->assertSee('Buka jam berapa kak?')->assertSee('Draf, tidak dikirim');
        $this->get(BranchResource::getUrl('index'))->assertOk()->assertSee('Pitcar Purbalingga');
        $this->get(BranchResource::getUrl('edit', ['record' => $this->branch]))->assertOk();
        $this->get(CsBotSettings::getUrl())->assertOk()->assertSee('Mincar');
    }

    public function test_only_admins_see_the_cs_bot(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'manager', 'is_active' => true]));

        $this->get(InboundResource::getUrl('index'))->assertForbidden();
        $this->get(BranchResource::getUrl('index'))->assertForbidden();
        $this->get(CsBotSettings::getUrl())->assertForbidden();
    }

    public function test_a_branch_is_added_from_the_panel_and_starts_off_in_draft(): void
    {
        $this->actingAs($this->admin());

        Livewire::test(CreateBranch::class)
            ->fillForm(['name' => 'Pitcar Batam', 'slug' => 'batam', 'tebar_profile_id' => 'ws-batam', 'knowledge' => 'Alamat: Batam'])
            ->call('create')
            ->assertHasNoFormErrors();

        $branch = Branch::where('slug', 'batam')->firstOrFail();
        $this->assertFalse($branch->is_active);
        $this->assertSame(Branch::DRAFT, $branch->mode);
        $this->assertSame('ws-batam', $branch->tebar_profile_id);
    }

    public function test_a_branch_goes_live_from_the_panel(): void
    {
        $this->actingAs($this->admin());

        Livewire::test(EditBranch::class, ['record' => $this->branch->getRouteKey()])
            ->fillForm(['mode' => Branch::LIVE])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertTrue($this->branch->refresh()->isLive());
    }

    public function test_the_settings_page_switches_the_bot_and_saves_the_style(): void
    {
        $this->actingAs($this->admin());

        Livewire::test(CsBotSettings::class)
            ->assertFormSet(['enabled' => true])
            ->fillForm(['enabled' => false, 'style' => 'Kamu Mincar. Balas singkat.'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertFalse(Settings::enabled());
        $this->assertSame('Kamu Mincar. Balas singkat.', Settings::style());
    }

    public function test_cs_marks_a_handoff_done(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin);
        $this->claude->triage = ['kategori' => 'komplain', 'sembunyikan' => false, 'alasan' => 'kecewa'];
        $inbound = $this->comment('Kecewa banget');
        app(Responder::class)->handle($inbound);

        $this->assertSame('1', InboundResource::getNavigationBadge());

        Livewire::test(ListInbounds::class)
            ->assertCanSeeTableRecords([$inbound])
            ->callTableAction('resolve', $inbound);

        $handoff = $inbound->refresh()->handoff;
        $this->assertNotNull($handoff->resolved_at);
        $this->assertSame($admin->id, $handoff->resolved_by);
        $this->assertNull(InboundResource::getNavigationBadge());
        $this->assertSame(Inbound::HANDED_OFF, $inbound->status);
    }
}
