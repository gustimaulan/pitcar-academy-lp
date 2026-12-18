<?php

namespace Tests\Feature\CsBot;

use App\CsBot\Jobs\ProcessInbound;
use App\CsBot\Models\Inbound;
use App\CsBot\Settings;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Queue;

class PollerTest extends CsBotTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
    }

    public function test_polling_twice_stores_a_message_once_and_queues_one_delayed_job(): void
    {
        $this->tebar->comments = [$this->commentRow('c1', 'Buka jam berapa kak?')];
        $this->tebar->open = [$this->conversationRow('v1')];

        $this->artisan('csbot:poll')->assertSuccessful();
        $this->artisan('csbot:poll')->assertSuccessful();

        $this->assertSame(2, Inbound::count());
        Queue::assertPushed(ProcessInbound::class, 2);
        Queue::assertPushed(ProcessInbound::class, fn (ProcessInbound $job) => $job->delay !== null);

        $comment = Inbound::where('kind', 'comment')->firstOrFail();
        $this->assertSame('c1', $comment->tebar_id);
        $this->assertSame($this->branch->id, $comment->branch_id);
        $this->assertSame('budi', $comment->author_username);
        $this->assertSame('Servis berkala bikin mobil awet.', $comment->context['post_text']);

        $dm = Inbound::where('kind', 'dm')->firstOrFail();
        $this->assertSame('v1', $dm->conversation_id);
        $this->assertSame('v1@2026-12-18T03:00:00.000Z', $dm->tebar_id);
    }

    public function test_a_new_customer_message_in_the_same_conversation_is_a_new_row(): void
    {
        $this->tebar->open = [$this->conversationRow('v1')];
        $this->artisan('csbot:poll');

        $this->tebar->open = [$this->conversationRow('v1', ['last_message_at' => '2026-12-18T03:05:00.000Z'])];
        $this->artisan('csbot:poll');

        $this->assertSame(2, Inbound::where('conversation_id', 'v1')->count());
    }

    public function test_only_workspaces_of_active_branches_are_stored(): void
    {
        $this->tebar->comments = [$this->commentRow('c1', 'Halo', ['profile_id' => 'ws-lain'])];
        $this->artisan('csbot:poll');
        $this->assertSame(0, Inbound::count());

        $this->branch->update(['is_active' => false]);
        $this->tebar->comments = [$this->commentRow('c2', 'Halo')];
        $this->artisan('csbot:poll');
        $this->assertSame(0, Inbound::count());
    }

    public function test_our_own_comments_and_conversations_we_answered_last_are_not_stored(): void
    {
        $this->tebar->comments = [
            $this->commentRow('c1', '@budi siap kak', ['author_username' => null]),
            $this->commentRow('c2', 'Siap kak', ['author_username' => 'PitcarService.Purbalingga']),
        ];
        $this->tebar->open = [$this->conversationRow('v1', ['last_message_direction' => 'out'])];

        $this->artisan('csbot:poll');

        $this->assertSame(0, Inbound::count());
        Queue::assertNothingPushed();
    }

    public function test_nothing_is_fetched_while_the_bot_is_off_or_has_no_key(): void
    {
        $this->tebar->comments = [$this->commentRow('c1', 'Halo')];

        Settings::put('enabled', false);
        $this->artisan('csbot:poll')->assertSuccessful();
        $this->assertSame(0, Inbound::count());

        Settings::put('enabled', true);
        $this->tebar->on = false;
        $this->artisan('csbot:poll')->assertSuccessful();
        $this->assertSame(0, Inbound::count());
    }

    public function test_the_poll_is_scheduled_every_two_minutes(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($event) => str_contains((string) $event->command, 'csbot:poll'));

        $this->assertCount(1, $events);
        $this->assertSame('*/2 * * * *', $events->first()->expression);
    }
}
