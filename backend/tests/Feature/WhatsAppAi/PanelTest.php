<?php

namespace Tests\Feature\WhatsAppAi;

use App\Filament\Pages\WhatsAppAiSettings;
use App\Filament\Resources\WaConversations\Pages\ListWaConversations;
use App\Filament\Resources\WaConversations\Pages\ViewWaConversation;
use App\Filament\Resources\WaConversations\WaConversationResource;
use App\Models\AppSetting;
use App\Models\User;
use App\Models\WaConversation;
use App\Services\WhatsAppAi\Settings;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

class PanelTest extends WhatsAppAiTestCase
{
    private function handedOff(): WaConversation
    {
        $conversation = WaConversation::create([
            'phone' => self::PHONE, 'name' => 'John Doe', 'kirim_contact_id' => 'ctc_01HXYZABCDEFGHJKMNPQRSTVWX', 'phone_number_id' => '106540352242922',
            'handed_off_at' => now(), 'handoff_reason' => 'komplain', 'handoff_summary' => 'Materi tidak sesuai', 'handoff_label_at' => now(),
            'last_inbound_at' => now(), 'last_message_at' => now(), 'last_message_preview' => 'Materinya tidak sesuai',
        ]);
        $conversation->messages()->create(['direction' => 'in', 'sender' => 'customer', 'type' => 'text', 'body' => 'Materinya tidak sesuai', 'status' => 'received', 'sent_at' => now(), 'processed_at' => now()]);
        $conversation->messages()->create(['direction' => 'out', 'sender' => 'ai', 'type' => 'text', 'body' => 'Halo kak', 'status' => 'sent', 'intent' => 'sapaan', 'sent_at' => now(), 'processed_at' => now(), 'input_tokens' => 10]);

        return $conversation;
    }

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel('admin');
        $this->actingAs($this->admin());
    }

    public function test_the_list_shows_chats_with_their_status(): void
    {
        $conversation = $this->handedOff();

        Livewire::test(ListWaConversations::class)
            ->assertSuccessful()
            ->assertCanSeeTableRecords([$conversation])
            ->assertSee('Diserahkan ke CS')
            ->assertSee('John Doe');
    }

    public function test_the_thread_shows_both_sides_and_the_handoff_reason(): void
    {
        $conversation = $this->handedOff();

        Livewire::test(ViewWaConversation::class, ['record' => $conversation->getRouteKey()])
            ->assertSuccessful()
            ->assertSee('Materinya tidak sesuai')
            ->assertSee('Halo kak')
            ->assertSee('Materi tidak sesuai');
    }

    public function test_release_to_ai_clears_the_handoff_and_removes_the_label(): void
    {
        $conversation = $this->handedOff();
        $this->fakeKirimdev();

        Livewire::test(ViewWaConversation::class, ['record' => $conversation->getRouteKey()])
            ->callAction('release')
            ->assertNotified('Dikembalikan ke AI');

        $this->assertFalse($conversation->fresh()->isHandedOff());
        Http::assertSent(fn ($r) => $r->method() === 'DELETE' && str_contains($r->url(), '/labels/'));
    }

    public function test_pause_and_resume_actions(): void
    {
        $conversation = WaConversation::create(['phone' => self::PHONE, 'last_inbound_at' => now()]);

        Livewire::test(ViewWaConversation::class, ['record' => $conversation->getRouteKey()])
            ->assertActionVisible('pause')->assertActionHidden('release')->assertActionHidden('resume')
            ->callAction('pause');
        $this->assertTrue($conversation->fresh()->isPaused());

        Livewire::test(ViewWaConversation::class, ['record' => $conversation->getRouteKey()])
            ->assertActionHidden('pause')->assertActionVisible('resume')
            ->callAction('resume');
        $this->assertFalse($conversation->fresh()->isPaused());
    }

    public function test_settings_save_and_default_to_off(): void
    {
        AppSetting::where('key', 'like', 'wa_ai.%')->delete();
        $this->assertFalse(Settings::enabled());

        Livewire::test(WhatsAppAiSettings::class)
            ->assertSuccessful()
            ->fillForm([
                'enabled' => true, 'handoff_label' => 'butuh-cs', 'handoff_message' => 'Tim kami segera membalas.',
                'business_hours_note' => '', 'payment_note' => '', 'debounce_seconds' => 30, 'human_silence_hours' => 4,
                'max_replies_per_day' => 100, 'max_replies_per_number_per_hour' => 5,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertTrue(Settings::enabled());
        $this->assertSame(30, Settings::debounceSeconds());
        $this->assertSame(4, Settings::humanSilenceHours());
        $this->assertSame(100, Settings::maxRepliesPerDay());
        $this->assertSame('Tim kami segera membalas.', Settings::handoffMessage());
    }

    public function test_only_admins_open_the_settings_and_consultants_see_no_chats(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'consultant', 'is_active' => true]));

        $this->assertFalse(WhatsAppAiSettings::canAccess());
        $this->assertFalse(WaConversationResource::canViewAny());
    }
}
