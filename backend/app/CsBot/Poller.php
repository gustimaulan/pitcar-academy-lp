<?php

namespace App\CsBot;

use App\CsBot\Jobs\ProcessInbound;
use App\CsBot\Models\Branch;
use App\CsBot\Models\Inbound;
use App\CsBot\Tebar\TebarClient;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;

/**
 * Asks Tebar what is waiting for an answer and stores what is new. Only
 * workspaces of active branches are stored. Each new row gets one job, delayed
 * so the answer does not arrive suspiciously fast.
 */
class Poller
{
    public function __construct(private TebarClient $tebar) {}

    /** @return ?array{comments: int, dms: int} null when the bot is off or has no Tebar key */
    public function run(): ?array
    {
        if (! Settings::enabled() || ! $this->tebar->configured()) {
            return null;
        }

        $branches = Branch::where('is_active', true)->whereNotNull('tebar_profile_id')->get()->keyBy('tebar_profile_id');

        if ($branches->isEmpty()) {
            return ['comments' => 0, 'dms' => 0];
        }

        return [
            'comments' => $this->each(fn (?string $cursor) => $this->tebar->unrepliedComments($cursor), fn (array $row) => $this->comment($row, $branches)),
            'dms' => $this->each(fn (?string $cursor) => $this->tebar->openConversations($cursor), fn (array $row) => $this->dm($row, $branches)),
        ];
    }

    /**
     * Walks the pages, newest first, and stops at the first page with nothing new:
     * what lies behind it was stored by an earlier run.
     *
     * @param  callable(?string): array{data: list<array<string, mixed>>, next_cursor: ?string}  $fetch
     * @param  callable(array<string, mixed>): bool  $store
     */
    private function each(callable $fetch, callable $store): int
    {
        $new = 0;
        $cursor = null;

        for ($page = 0; $page < (int) config('csbot.max_pages', 5); $page++) {
            $result = $fetch($cursor);
            $added = count(array_filter(array_map($store, $result['data'])));
            $new += $added;
            $cursor = $result['next_cursor'];

            if ($cursor === null || $added === 0) {
                break;
            }
        }

        return $new;
    }

    private function comment(array $row, Collection $branches): bool
    {
        $branch = $branches->get((string) ($row['profile_id'] ?? ''));
        $author = $row['author_username'] ?? null;
        $account = (array) ($row['account'] ?? []);

        // Tebar also lists the account's own replies, without an author. Those are ours, not a customer's.
        if ($branch === null || empty($row['id']) || blank($author) || strcasecmp((string) $author, (string) ($account['username'] ?? '')) === 0) {
            return false;
        }

        $parent = (array) ($row['parent'] ?? []);

        return $this->store($branch, Inbound::COMMENT, (string) $row['id'], [
            'account_id' => $account['id'] ?? null,
            'account_username' => $account['username'] ?? null,
            'platform' => $account['platform'] ?? null,
            'author_username' => $author,
            'text' => $row['text'] ?? null,
            'received_at' => $row['commented_at'] ?? null,
            'context' => [
                'post_text' => str((string) (($row['post']['text'] ?? '')))->limit(1500)->toString(),
                'post_permalink' => $row['post_permalink'] ?? null,
                'parent_author' => $parent['author_username'] ?? null,
                'parent_text' => isset($parent['text']) ? str((string) $parent['text'])->limit(500)->toString() : null,
                'replies' => count((array) ($row['replies'] ?? [])),
            ],
        ]);
    }

    private function dm(array $row, Collection $branches): bool
    {
        $branch = $branches->get((string) ($row['profile_id'] ?? ''));

        if ($branch === null || empty($row['id']) || ($row['last_message_direction'] ?? null) !== 'in' || empty($row['last_message_at'])) {
            return false;
        }

        $account = (array) ($row['account'] ?? []);
        $contact = (array) ($row['contact'] ?? []);

        // One row per customer message: the stamp of the last message makes a new message a new row.
        return $this->store($branch, Inbound::DM, $row['id'].'@'.$row['last_message_at'], [
            'conversation_id' => (string) $row['id'],
            'account_id' => $account['id'] ?? null,
            'account_username' => $account['username'] ?? null,
            'platform' => $account['platform'] ?? null,
            'author_username' => $contact['username'] ?? null,
            'author_name' => $contact['name'] ?? null,
            'text' => $row['last_message_preview'] ?? null,
            'received_at' => $row['last_message_at'],
            'context' => ['last_message_at' => $row['last_message_at']],
        ]);
    }

    /** @param  array<string, mixed>  $values */
    private function store(Branch $branch, string $kind, string $tebarId, array $values): bool
    {
        if (Inbound::where('kind', $kind)->where('tebar_id', $tebarId)->exists()) {
            return false;
        }

        try {
            $inbound = Inbound::create(['branch_id' => $branch->id, 'kind' => $kind, 'tebar_id' => $tebarId, ...$values]);
        } catch (UniqueConstraintViolationException) {
            // Another poll stored it between the check and the insert.
            return false;
        }

        [$min, $max] = config('csbot.delay.'.$kind);
        ProcessInbound::dispatch($inbound->id)->delay(now()->addSeconds(random_int((int) $min, max((int) $min, (int) $max))));

        return true;
    }
}
