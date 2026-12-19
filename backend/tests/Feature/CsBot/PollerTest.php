<?php

namespace Tests\Feature\CsBot;

use App\CsBot\Jobs\ProcessInbound;
use App\CsBot\Models\Branch;
use App\CsBot\Models\Inbound;
use App\CsBot\Poller;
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
        config(['csbot.max_age_days' => 0]); // the fixture rows carry a fixed date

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
        config(['csbot.max_age_days' => 0]);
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

    public function test_each_branch_is_asked_in_its_own_workspace_and_gets_only_its_own_messages(): void
    {
        $batam = Branch::create(['name' => 'Pitcar Batam', 'slug' => 'batam', 'tebar_profile_id' => 'batam', 'is_active' => true]);
        $this->tebar->aliases = ['batam' => '11111111-2222-4333-8444-555555555555'];
        $this->tebar->comments = [
            $this->commentRow('c1', 'Halo Purbalingga'),
            $this->commentRow('c2', 'Halo Batam', ['profile_id' => '11111111-2222-4333-8444-555555555555']),
        ];

        $this->artisan('csbot:poll');

        $this->assertSame($this->branch->id, Inbound::where('tebar_id', 'c1')->value('branch_id'));
        $this->assertSame($batam->id, Inbound::where('tebar_id', 'c2')->value('branch_id'));
        $this->assertSame('11111111-2222-4333-8444-555555555555', $batam->refresh()->tebar_profile_uuid);
    }

    public function test_a_branch_never_gets_another_workspaces_messages_when_tebar_ignores_the_workspace_asked_for(): void
    {
        $utama = '87307a31-804f-4bb6-838f-c020855cd4c0';
        $this->branch->update(['tebar_profile_id' => $utama]);
        $batam = Branch::create(['name' => 'Pitcar Batam', 'slug' => 'batam', 'tebar_profile_id' => 'batam', 'is_active' => true]);
        $tegal = Branch::create(['name' => 'Pitcar Tegal', 'slug' => 'tegal', 'tebar_profile_id' => '99999999-2222-4333-8444-555555555555', 'is_active' => true]);
        $this->tebar->ignoresProfile = true;
        $this->tebar->comments = [$this->commentRow('c1', 'Halo', ['profile_id' => $utama])];

        $this->artisan('csbot:poll');
        $this->artisan('csbot:poll');

        $this->assertSame(1, Inbound::count());
        $this->assertSame($this->branch->id, Inbound::firstOrFail()->branch_id);
        $this->assertNull($batam->refresh()->tebar_profile_uuid);
        $this->assertSame(0, $tegal->inbound()->count());
    }

    public function test_changing_a_branchs_workspace_forgets_the_workspace_it_had_learned(): void
    {
        $this->branch->forceFill(['tebar_profile_uuid' => 'old'])->save();

        $this->branch->update(['tebar_profile_id' => 'purbalingga-baru']);

        $this->assertNull($this->branch->refresh()->tebar_profile_uuid);
    }

    public function test_messages_older_than_three_days_are_not_stored(): void
    {
        $this->tebar->comments = [
            $this->commentRow('c-new', 'Baru', ['commented_at' => now()->subDays(2)->toIso8601String()]),
            $this->commentRow('c-old', 'Lama', ['commented_at' => now()->subDays(4)->toIso8601String()]),
        ];
        $this->tebar->open = [
            $this->conversationRow('v-new', ['last_message_at' => now()->subHours(5)->toIso8601String()]),
            $this->conversationRow('v-old', ['last_message_at' => now()->subDays(4)->toIso8601String()]),
        ];

        $this->artisan('csbot:poll');

        $this->assertSame(['c-new'], Inbound::where('kind', 'comment')->pluck('tebar_id')->all());
        $this->assertSame(['v-new'], Inbound::where('kind', 'dm')->pluck('conversation_id')->all());
        $this->assertSame(3, (require config_path('csbot.php'))['max_age_days']);

        config(['csbot.max_age_days' => 0]);
        $this->artisan('csbot:poll');
        $this->assertSame(4, Inbound::count());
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

    public function test_a_comment_keeps_the_kind_and_thumbnail_of_its_post(): void
    {
        $this->tebar->comments = [$this->commentRow('c-media', 'Keren', ['post' => ['media_type' => 'VIDEO', 'thumbnail_url' => 'https://cdn.example/thumb.jpg']])];

        app(Poller::class)->run();

        $context = Inbound::where('tebar_id', 'c-media')->firstOrFail()->context;
        $this->assertSame('VIDEO', $context['post_media']);
        $this->assertSame('https://cdn.example/thumb.jpg', $context['post_thumbnail']);
    }
}
