<?php

namespace Tests\Feature\CsBot;

use App\CsBot\Brain\Claude;
use App\CsBot\Models\Branch;
use App\CsBot\Models\Inbound;
use App\CsBot\Settings;
use App\CsBot\Tebar\TebarClient;
use App\CsBot\Tebar\TebarError;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

abstract class CsBotTestCase extends TestCase
{
    use RefreshDatabase;

    protected const PROFILE = 'ws-purbalingga';

    protected FakeTebar $tebar;

    protected FakeCsClaude $claude;

    protected Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tebar = new FakeTebar;
        $this->claude = new FakeCsClaude;
        $this->app->instance(TebarClient::class, $this->tebar);
        $this->app->instance(Claude::class, $this->claude);

        Settings::put('enabled', true);

        $this->branch = Branch::create([
            'name' => 'Pitcar Purbalingga',
            'slug' => 'purbalingga',
            'tebar_profile_id' => self::PROFILE,
            'is_active' => true,
            'knowledge' => "Alamat: Jl. Contoh No. 1, Purbalingga\nJam buka: Senin sampai Sabtu, 08.00 sampai 17.00 WIB\nBooking: https://wa.me/6281200000001\nPromo: ganti oli Rp150.000 sampai 31 Desember 2026",
            'cs_whatsapp' => '6281200000001',
        ]);
    }

    /** A comment as Tebar's list_comments returns it. */
    protected function commentRow(string $id, string $text, array $overrides = []): array
    {
        return array_replace_recursive([
            'id' => $id,
            'profile_id' => self::PROFILE,
            'account' => ['id' => 'acc-1', 'platform' => 'instagram', 'username' => 'pitcarservice.purbalingga'],
            'post_permalink' => 'https://www.instagram.com/p/ABC/',
            'post' => ['text' => 'Servis berkala bikin mobil awet.'],
            'parent_comment_id' => null,
            'parent' => null,
            'author_username' => 'budi',
            'text' => $text,
            'reply_status' => 'unreplied',
            'commented_at' => now()->subMinutes(3)->toIso8601String(),
            'replies' => [],
        ], $overrides);
    }

    /** A conversation as Tebar's list_conversations returns it. */
    protected function conversationRow(string $id, array $overrides = []): array
    {
        return array_replace_recursive([
            'id' => $id,
            'profile_id' => self::PROFILE,
            'account' => ['id' => 'acc-1', 'platform' => 'instagram', 'username' => 'pitcarservice.purbalingga'],
            'contact' => ['username' => 'sari', 'name' => 'Sari'],
            'status' => 'open',
            'last_message_at' => '2026-12-18T03:00:00.000Z',
            'last_message_preview' => 'Halo',
            'last_message_direction' => 'in',
            'window_expires_at' => now()->addHours(20)->toIso8601String(),
            'held_by_other_app' => false,
        ], $overrides);
    }

    protected function comment(string $text = 'Buka jam berapa kak?', array $attributes = []): Inbound
    {
        return Inbound::create([
            'branch_id' => $this->branch->id,
            'kind' => Inbound::COMMENT,
            'tebar_id' => 'c-'.uniqid(),
            'account_id' => 'acc-1',
            'account_username' => 'pitcarservice.purbalingga',
            'platform' => 'instagram',
            'author_username' => 'budi',
            'text' => $text,
            'context' => ['post_text' => 'Servis berkala bikin mobil awet.', 'post_permalink' => 'https://www.instagram.com/p/ABC/', 'replies' => 0],
            'received_at' => now(),
            ...$attributes,
        ]);
    }

    /** A stored DM row, with the conversation Tebar will return for it. */
    protected function dm(string $text = 'Buka jam berapa kak?', array $conversation = [], ?array $messages = null): Inbound
    {
        $id = 'conv-'.uniqid();
        $row = $this->conversationRow($id, $conversation);
        $this->tebar->conversations[$id] = [
            'conversation' => $row,
            'messages' => $messages ?? [['direction' => 'in', 'text' => $text, 'sent_at' => $row['last_message_at']]],
        ];

        return Inbound::create([
            'branch_id' => $this->branch->id,
            'kind' => Inbound::DM,
            'tebar_id' => $id.'@2026-12-18T03:00:00.000Z',
            'conversation_id' => $id,
            'account_id' => 'acc-1',
            'account_username' => 'pitcarservice.purbalingga',
            'platform' => 'instagram',
            'author_username' => 'sari',
            'text' => $text,
            'context' => ['last_message_at' => '2026-12-18T03:00:00.000Z'],
            'received_at' => now(),
        ]);
    }

    protected function live(): void
    {
        $this->branch->update(['mode' => Branch::LIVE]);
    }

    protected function admin(): User
    {
        return User::factory()->create(['role' => 'admin', 'is_active' => true]);
    }
}

/** Tebar without the network: serves what the test put in, records what the bot did. */
class FakeTebar implements TebarClient
{
    public bool $on = true;

    /** @var list<array<string, mixed>> */
    public array $comments = [];

    /** @var list<array<string, mixed>> */
    public array $open = [];

    /** @var array<string, array{conversation: array, messages: list<array>}> */
    public array $conversations = [];

    /** @var list<array{0: string, 1: string, 2?: string}> every write, in order: [method, id, text or status] */
    public array $calls = [];

    /** The workspace the bot asked for last. */
    public ?string $profile = null;

    /** @var array<string, string> External ID => workspace id, as set in Tebar */
    public array $aliases = [];

    /** true: Tebar ignores the workspace asked for and answers for its default one, whatever was asked. */
    public bool $ignoresProfile = false;

    public function forProfile(?string $profile): static
    {
        $this->profile = $profile;

        return $this;
    }

    /** @param  list<array<string, mixed>>  $rows */
    private function mine(array $rows): array
    {
        if ($this->ignoresProfile) {
            return $rows;
        }

        $workspace = $this->aliases[$this->profile] ?? $this->profile;

        return array_values(array_filter($rows, fn (array $row) => ($row['profile_id'] ?? null) === $workspace));
    }

    /** Thrown by the next send, then cleared. */
    public ?TebarError $failNextSend = null;

    public function configured(): bool
    {
        return $this->on;
    }

    public function unrepliedComments(?string $cursor = null): array
    {
        return ['data' => $this->mine($this->comments), 'next_cursor' => null];
    }

    public function openConversations(?string $cursor = null): array
    {
        return ['data' => $this->mine($this->open), 'next_cursor' => null];
    }

    public function conversation(string $id): array
    {
        return $this->conversations[$id] ?? throw new TebarError('not found');
    }

    /** @var list<array<string, mixed>> */
    public array $accounts = [['id' => 'acc-1', 'profile_id' => 'ws-purbalingga', 'platform' => 'instagram', 'username' => 'pitcarservice.purbalingga', 'status' => 'active']];

    /** @var array<string, list<array<string, mixed>>> account id => its posts */
    public array $posts = [];

    public int $postReads = 0;

    public function accounts(): array
    {
        return $this->mine($this->accounts);
    }

    public function posts(string $accountId, int $limit = 30): array
    {
        $this->postReads++;

        return array_slice($this->posts[$accountId] ?? [], 0, $limit);
    }

    public function replyToComment(string $commentId, string $text): void
    {
        $this->send(['replyToComment', $commentId, $text]);
    }

    public function sendDm(string $conversationId, string $text): void
    {
        $this->send(['sendDm', $conversationId, $text]);
    }

    public function setCommentStatus(string $commentId, string $status): void
    {
        $this->calls[] = ['setCommentStatus', $commentId, $status];
    }

    public function markConversationDone(string $conversationId): void
    {
        $this->calls[] = ['markConversationDone', $conversationId];
    }

    public function hideComment(string $commentId): void
    {
        $this->send(['hideComment', $commentId]);
    }

    /** @return list<array> the writes made with $method */
    public function made(string $method): array
    {
        return array_values(array_filter($this->calls, fn (array $call) => $call[0] === $method));
    }

    private function send(array $call): void
    {
        if ($error = $this->failNextSend) {
            $this->failNextSend = null;

            throw $error;
        }

        $this->calls[] = $call;
    }
}

/** Claude without the network: the triage tool and the answer tool each answer what the test scripted. */
class FakeCsClaude extends Claude
{
    public bool $on = true;

    public bool $fail = false;

    /** @var list<array<string, mixed>> */
    public array $calls = [];

    public ?array $triage = ['kategori' => 'info', 'sembunyikan' => false, 'alasan' => 'tanya jam buka'];

    public ?array $answer = ['aksi' => 'balas', 'teks' => 'Siap kak, Pitcar Purbalingga buka Senin sampai Sabtu ya 🙏', 'alasan' => 'tanya jam buka, ada di Knowledge', 'yakin' => 0.9];

    /** @var array<string, ?array<string, mixed>> what a tool other than triage and answer returns, by tool name */
    public array $drafts = [];

    public bool $refuse = false;

    public function configured(): bool
    {
        return $this->on;
    }

    public function decide(array $system, array $messages, array $tool, string $model, int $maxTokens = 1000, string $effort = 'low'): array
    {
        $this->calls[] = compact('system', 'messages', 'tool', 'model', 'maxTokens', 'effort');

        if ($this->fail) {
            throw new RuntimeException('overloaded');
        }

        return [
            'input' => array_key_exists($tool['name'], $this->drafts) ? $this->drafts[$tool['name']] : ($tool['name'] === 'triase' ? $this->triage : $this->answer),
            'usage' => ['input_tokens' => 400, 'output_tokens' => 30, 'cache_read_tokens' => 1000, 'cache_write_tokens' => 0],
            'refused' => $this->refuse,
        ];
    }
}
