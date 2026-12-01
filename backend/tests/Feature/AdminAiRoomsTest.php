<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Filament\Pages\AiAssistant;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class AdminAiRoomsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        config(['ai.api_key' => 'test-key']);
        Filament::setCurrentPanel('admin');
        $this->admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
        $this->actingAs($this->admin);
    }

    private function room(string $title, ?User $owner = null, int $minutesAgo = 0): AiConversation
    {
        $room = AiConversation::create(['user_id' => ($owner ?? $this->admin)->id, 'title' => $title]);
        $room->messages()->create(['role' => 'user', 'content' => $title]);
        $room->messages()->create(['role' => 'assistant', 'content' => 'Jawaban untuk '.$title, 'status' => AiMessage::DONE]);
        $room->forceFill(['updated_at' => now()->subMinutes($minutesAgo)])->saveQuietly();

        return $room;
    }

    public function test_lists_own_rooms_newest_first_and_opens_the_last_used(): void
    {
        $older = $this->room('Penjualan minggu lalu', minutesAgo: 60);
        $newer = $this->room('Iklan Meta bulan ini', minutesAgo: 5);
        $this->room('Punya admin lain', User::factory()->create(['role' => UserRole::Manager]));

        Livewire::test(AiAssistant::class)
            ->assertSet('conversationId', $newer->id)
            ->assertSeeInOrder(['Riwayat chat (2)', 'Iklan Meta bulan ini', 'Penjualan minggu lalu'])
            ->assertDontSee('Punya admin lain')
            ->assertSee('Jawaban untuk Iklan Meta bulan ini')
            ->call('open', $older->id)
            ->assertSet('conversationId', $older->id)
            ->assertSee('Jawaban untuk Penjualan minggu lalu');
    }

    public function test_a_question_goes_into_the_open_room_only(): void
    {
        $older = $this->room('Penjualan', minutesAgo: 60);
        $this->room('Iklan', minutesAgo: 5);

        Livewire::test(AiAssistant::class)
            ->call('open', $older->id)
            ->set('question', 'Bandingkan dengan bulan lalu')
            ->call('ask')
            ->assertHasNoErrors();

        $this->assertSame(4, $older->messages()->count());
        $this->assertSame('Bandingkan dengan bulan lalu', $older->messages()->where('role', 'user')->reorder('id', 'desc')->value('content'));
    }

    public function test_new_chat_starts_empty_and_is_reused_while_untouched(): void
    {
        $this->room('Penjualan');

        $page = Livewire::test(AiAssistant::class)->call('newConversation');
        $blank = $page->get('conversationId');
        $page->call('newConversation')->assertSet('conversationId', $blank);

        $this->assertSame(0, AiConversation::find($blank)->messages()->count());
        $this->assertSame(2, AiConversation::where('user_id', $this->admin->id)->count());
    }

    public function test_rename_keeps_the_room_in_place(): void
    {
        $room = $this->room('Pertanyaan panjang tentang penjualan', minutesAgo: 30);
        $before = $room->updated_at->toDateTimeString();

        Livewire::test(AiAssistant::class)
            ->call('startRename', $room->id)
            ->set('renameTitle', '   ')
            ->call('saveRename')
            ->assertHasErrors(['renameTitle' => 'required'])
            ->set('renameTitle', '  Laporan   penjualan  ')
            ->call('saveRename')
            ->assertHasNoErrors()
            ->assertSet('renamingId', null);

        $this->assertSame('Laporan penjualan', $room->fresh()->title);
        $this->assertSame($before, $room->fresh()->updated_at->toDateTimeString());
    }

    public function test_delete_hides_the_room_and_opens_the_next_one(): void
    {
        $older = $this->room('Penjualan', minutesAgo: 60);
        $newer = $this->room('Iklan', minutesAgo: 5);

        Livewire::test(AiAssistant::class)
            ->call('askDelete', $newer->id)
            ->assertSee('Hapus chat ini?')
            ->call('delete', $newer->id)
            ->assertSet('conversationId', $older->id)
            ->assertDontSee('Jawaban untuk Iklan');

        $this->assertSoftDeleted($newer);
    }

    public function test_another_admins_room_cannot_be_opened_renamed_or_deleted(): void
    {
        $theirs = $this->room('Rahasia', User::factory()->create(['role' => UserRole::Admin]));
        $page = Livewire::test(AiAssistant::class);

        foreach (['open', 'startRename', 'askDelete', 'delete'] as $method) {
            try {
                $page->call($method, $theirs->id);
                $this->fail("{$method} accepted another admin's room");
            } catch (ModelNotFoundException) {
                // Expected.
            }
        }

        $this->assertNotSoftDeleted($theirs);
    }
}
