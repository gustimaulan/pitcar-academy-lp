<?php

namespace App\CsBot;

use App\CsBot\Jobs\ProcessInbound;
use App\CsBot\Models\Branch;
use App\CsBot\Models\Inbound;
use App\CsBot\Tebar\TebarClient;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Asks Tebar what is waiting for an answer and stores what is new, one
 * workspace (branch) at a time, because Tebar answers for one workspace per
 * connection. Only active branches are asked. Each new row gets one job, delayed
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

        $found = ['comments' => 0, 'dms' => 0];

        foreach (Branch::where('is_active', true)->whereNotNull('tebar_profile_id')->orderBy('id')->get() as $branch) {
            $tebar = $this->tebar->forProfile($branch->tebar_profile_id);

            $found['comments'] += $this->each(fn (?string $cursor) => $tebar->unrepliedComments($cursor), fn (array $row) => $this->comment($row, $branch));
            $found['dms'] += $this->each(fn (?string $cursor) => $tebar->openConversations($cursor), fn (array $row) => $this->dm($row, $branch));
        }

        return $found;
    }

    /**
     * Is this row really from the branch's workspace? Tebar falls back to the
     * key's default workspace when it does not know the one asked for, and a
     * branch answering another branch's customers from its own Knowledge is
     * the worst mistake this bot can make. So the workspace id on the row must
     * match the branch; a branch set up with an External ID learns its id from
     * the first row, unless another branch already owns that workspace.
     */
    private function belongs(array $row, Branch $branch): bool
    {
        $profile = (string) ($row['profile_id'] ?? '');

        if ($profile === '') {
            return false;
        }

        $known = $branch->tebar_profile_uuid ?: (Str::isUuid((string) $branch->tebar_profile_id) ? $branch->tebar_profile_id : null);

        if ($known !== null) {
            return strcasecmp((string) $known, $profile) === 0;
        }

        $taken = Branch::where('id', '!=', $branch->id)
            ->where(fn ($q) => $q->where('tebar_profile_uuid', $profile)->orWhere('tebar_profile_id', $profile))
            ->exists();

        if ($taken) {
            Log::warning('csbot.workspace_mismatch', ['branch' => $branch->slug, 'asked' => $branch->tebar_profile_id, 'got' => $profile]);

            return false;
        }

        $branch->forceFill(['tebar_profile_uuid' => $profile])->save();

        return true;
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

    private function comment(array $row, Branch $branch): bool
    {
        $author = $row['author_username'] ?? null;
        $account = (array) ($row['account'] ?? []);

        // Tebar also lists the account's own replies, without an author. Those are ours, not a customer's.
        if (empty($row['id']) || blank($author) || Settings::tooOld($row['commented_at'] ?? null) || ! $this->belongs($row, $branch) || strcasecmp((string) $author, (string) ($account['username'] ?? '')) === 0) {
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
                'post_media' => $row['post']['media_type'] ?? null,
                'post_thumbnail' => $row['post']['thumbnail_url'] ?? null,
                'parent_author' => $parent['author_username'] ?? null,
                'parent_text' => isset($parent['text']) ? str((string) $parent['text'])->limit(500)->toString() : null,
                'replies' => count((array) ($row['replies'] ?? [])),
            ],
        ]);
    }

    private function dm(array $row, Branch $branch): bool
    {
        if (empty($row['id']) || ($row['last_message_direction'] ?? null) !== 'in' || empty($row['last_message_at']) || Settings::tooOld($row['last_message_at']) || ! $this->belongs($row, $branch)) {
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
