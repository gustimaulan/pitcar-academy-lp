<?php

namespace App\CsBot\Desk;

use App\CsBot\Brain\Claude;
use App\CsBot\Brain\Decider;
use App\CsBot\Brain\ReplyGuard;
use App\CsBot\Content;
use App\CsBot\Models\Branch;
use App\CsBot\Models\Handoff;
use App\CsBot\Models\Inbound;
use App\CsBot\Models\Reply;
use App\CsBot\Settings;
use App\CsBot\Tebar\TebarClient;
use App\CsBot\Tebar\TebarError;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * What a person does with the bot's messages from Sokasistem: read them, answer them, close them.
 * The caller says which branches it may see; nothing outside that scope is ever returned or touched.
 */
class Desk
{
    public const TABS = ['perlu', 'draf', 'dibalas', 'semua'];

    /** How many other comments of the same post a person sees beside the one opened. */
    private const NEIGHBOURS = 12;

    public function __construct(private TebarClient $tebar, private Decider $decider, private Content $content) {}

    /**
     * @param  list<string>|null  $scope  branch slugs, or null for every branch
     * @return array{rows: list<array<string, mixed>>, next: ?int, counts: array<string, int>}
     */
    public function inbox(?array $scope, string $tab, ?string $kind, ?string $search, ?int $before, int $limit): array
    {
        $query = $this->tab($this->scoped($scope), $tab)
            ->when($kind, fn (Builder $q) => $q->where('kind', $kind))
            ->when($before, fn (Builder $q) => $q->where('id', '<', $before))
            ->when(filled($search), function (Builder $q) use ($search) {
                $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim((string) $search)).'%';
                $q->where(fn (Builder $w) => $w->where('text', 'like', $like)->orWhere('author_username', 'like', $like)->orWhere('author_name', 'like', $like));
            });

        $rows = $query->with(['branch', 'latestReply', 'handoff'])->orderByDesc('id')->limit($limit + 1)->get();
        $more = $rows->count() > $limit;
        $rows = $rows->take($limit);

        return [
            'rows' => $rows->map(fn (Inbound $inbound) => $this->row($inbound))->values()->all(),
            'next' => $more ? $rows->last()->id : null,
            'counts' => [
                'perlu' => $this->tab($this->scoped($scope), 'perlu')->count(),
                'draf' => $this->tab($this->scoped($scope), 'draf')->count(),
            ],
        ];
    }

    /** @return array<string, mixed> the row, and the conversation around it */
    public function detail(?array $scope, int $id): array
    {
        $inbound = $this->find($scope, $id);
        $out = $this->row($inbound) + ['replies' => $inbound->replies()->orderBy('id')->get()->map(fn (Reply $r) => $this->sent($r))->all()];
        $context = (array) $inbound->context;

        if ($inbound->isComment()) {
            return $out + ['thread' => [
                'post' => (string) ($context['post_text'] ?? ''),
                'post_media' => $context['post_media'] ?? null,
                'post_thumbnail' => $context['post_thumbnail'] ?? null,
                'parent' => filled($context['parent_text'] ?? null)
                    ? ['author' => $context['parent_author'] ?? null, 'text' => $context['parent_text']]
                    : null,
                'others' => $this->others($inbound),
            ]];
        }

        // A DM is read as it is now: the customer may have written again, or a colleague may have answered in the app.
        try {
            $live = $this->tebar->forProfile($inbound->branch->tebar_profile_id)->conversation((string) $inbound->conversation_id);
        } catch (Throwable $e) {
            return $out + ['thread' => ['messages' => [], 'error' => 'Riwayat percakapan tidak bisa dibaca dari Tebar sekarang.']];
        }

        $expires = $live['conversation']['window_expires_at'] ?? null;
        // The reel, post or story each message is about, with its caption when it is the branch's own post.
        $shared = array_map(function (array $m) use ($inbound) {
            $item = Content::shared($m);

            return $item === null ? null : $item + ['text' => filled($item['url']) ? ($this->content->find($inbound->branch, $item['url'])['text'] ?? null) : null];
        }, $live['messages']);

        return $out + ['thread' => [
            'messages' => array_map(fn ($m, $i) => [
                'from' => ($m['direction'] ?? '') === 'in' ? 'customer' : 'us',
                'text' => (string) ($m['text'] ?? ''),
                'media' => ! empty($m['attachments']),
                'shared' => $shared[$i] ?? null,
                'at' => $m['sent_at'] ?? null,
            ], $live['messages'], array_keys($live['messages'])),
            'window_expires_at' => $expires,
            'window_open' => $expires !== null && strtotime((string) $expires) > time(),
        ]];
    }

    /**
     * A person's own answer, sent as it is: no fact check, since a person stands behind it.
     *
     * @return array<string, mixed> the row after sending
     */
    public function reply(?array $scope, int $id, string $text, string $actor, ?string $requestId = null): array
    {
        $inbound = $this->find($scope, $id);
        $text = trim($text);
        $limit = ReplyGuard::limit($inbound->kind, $inbound->platform);

        if ($text === '') {
            throw new DeskError('Tulis balasannya dulu.');
        }

        if (mb_strlen($text) > $limit) {
            throw new DeskError('Balasan terlalu panjang: '.mb_strlen($text).' dari paling banyak '.$limit.' karakter.');
        }

        // The same click sent twice (a retry after a timeout) must not answer the customer twice.
        if ($requestId !== null && ! Cache::add('csbot:desk:request:'.$requestId, 1, 900)) {
            throw new DeskError('Balasan ini sudah dikirim.', 409, 'duplicate');
        }

        $lock = Cache::lock('csbot:inbound:'.$inbound->id, 60);

        if (! $lock->get()) {
            throw new DeskError('Bot sedang memproses pesan ini. Coba lagi sebentar.', 409, 'busy');
        }

        try {
            $tebar = $this->tebar->forProfile($inbound->branch->tebar_profile_id);

            try {
                $inbound->isComment()
                    ? $tebar->replyToComment($inbound->tebar_id, $text)
                    : $tebar->sendDm((string) $inbound->conversation_id, $text);
            } catch (TebarError $e) {
                Log::warning('csbot.desk_send_failed', ['inbound' => $inbound->id, 'error' => $e->getMessage()]);

                throw new DeskError('Balasan tidak terkirim. '.$this->why($inbound, $e), 503, 'send_failed');
            }

            $inbound->replies()->create([
                'action' => Reply::MANUAL, 'text' => $text, 'mode' => 'live', 'sent_at' => now(), 'sent_by' => $actor,
            ]);
            $inbound->close(Inbound::REPLIED);
            $this->close($inbound, $actor);

            try {
                $inbound->isComment()
                    ? $tebar->setCommentStatus($inbound->tebar_id, 'replied')
                    : $tebar->markConversationDone((string) $inbound->conversation_id);
            } catch (Throwable $e) {
                report($e);
            }
        } finally {
            $lock->release();
        }

        return $this->row($inbound->fresh(['branch', 'latestReply', 'handoff']));
    }

    /** @return array<string, mixed> */
    public function resolve(?array $scope, int $id, string $actor): array
    {
        $inbound = $this->find($scope, $id);

        // A reply the platform refused has no handover to close, and may never be sendable (comment deleted).
        if ($inbound->status === Inbound::FAILED) {
            $inbound->close(Inbound::SKIPPED, 'ditutup_cs');
        } elseif ($inbound->handoff === null) {
            throw new DeskError('Pesan ini tidak sedang menunggu CS.');
        }

        $this->close($inbound, $actor);

        return $this->row($inbound->fresh(['branch', 'latestReply', 'handoff']));
    }

    /** @return array<string, mixed> */
    public function branch(Branch $branch): array
    {
        return [
            'slug' => $branch->slug,
            'name' => $branch->name,
            'is_active' => $branch->is_active,
            'mode' => $branch->mode,
            'has_facts' => $branch->facts() !== '',
            'knowledge' => (string) $branch->knowledge,
            'cs_whatsapp' => (string) $branch->cs_whatsapp,
            'shared_items' => count((array) $branch->shared_knowledge),
            'shared_at' => $branch->shared_knowledge_at?->toIso8601String(),
            'catalog_count' => (int) $branch->catalog_count,
            'catalog_at' => $branch->catalog_at?->toIso8601String(),
            'open' => Handoff::where('branch_id', $branch->id)->whereNull('resolved_at')->count(),
        ];
    }

    /**
     * What the bot would do with a message right now, with the settings as they are. Nothing is
     * stored and nothing reaches the customer: this is for a person tuning the style and Knowledge.
     *
     * @param  array<string, mixed>  $data  inbound_id, or branch + text with kind, platform, post_text, parent_text, history; style
     * @return array<string, mixed>
     */
    public function test(?array $scope, array $data): array
    {
        if (! $this->decider->configured()) {
            throw new DeskError('AI bot belum diatur di server, jadi belum bisa diuji.', 503, 'ai_off');
        }

        $history = [];

        if (filled($data['inbound_id'] ?? null)) {
            $inbound = $this->find($scope, (int) $data['inbound_id']);
            $text = trim((string) $inbound->text);

            if (! $inbound->isComment()) {
                [$text, $history] = $this->unanswered($inbound, $text);
            }
        } else {
            $branch = Branch::where('slug', (string) ($data['branch'] ?? ''))
                ->when($scope !== null, fn (Builder $q) => $q->whereIn('slug', $scope))->first();

            if ($branch === null) {
                throw new DeskError('Pilih cabang yang mau diuji.', 404, 'not_found');
            }

            $text = trim((string) ($data['text'] ?? ''));
            $kind = ($data['kind'] ?? null) === Inbound::DM ? Inbound::DM : Inbound::COMMENT;
            $inbound = new Inbound([
                'branch_id' => $branch->id, 'kind' => $kind, 'platform' => $data['platform'] ?? 'instagram',
                'account_username' => 'pitcar', 'author_username' => 'pelanggan', 'text' => $text,
                'context' => $kind === Inbound::COMMENT ? ['post_text' => $data['post_text'] ?? null, 'parent_text' => $data['parent_text'] ?? null] : [],
            ]);
            $inbound->setRelation('branch', $branch);

            foreach ((array) ($data['history'] ?? []) as $turn) {
                if (filled($turn['text'] ?? null)) {
                    $history[] = ['from' => ($turn['from'] ?? '') === 'us' ? 'Pitcar' : 'pelanggan', 'text' => (string) $turn['text']];
                }
            }
        }

        if ($text === '') {
            throw new DeskError('Pesan ini tidak punya teks untuk diuji.');
        }

        try {
            $result = $this->decider->decide($inbound, $text, $inbound->isComment() ? [] : $history, filled($data['style'] ?? null) ? (string) $data['style'] : null);
        } catch (Throwable $e) {
            Log::warning('csbot.test_failed', ['error' => $e->getMessage(), 'class' => $e::class]);

            // 503, not 502: Cloudflare replaces a 502 or 504 from the origin with its own page and the message is lost.
            throw new DeskError(Claude::failure($e), 503, 'ai_error');
        }

        $decision = $result['decision'];
        $handoff = $decision['handoff'] ?? null;

        return [
            'action' => $result['action'],
            'text' => $decision['text'] ?? null,
            'reason' => $decision['reason'] ?? null,
            'category' => $decision['category'] ?? null,
            'confidence' => $decision['confidence'] ?? null,
            'model' => $decision['model'] ?? null,
            'handoff' => $handoff === null ? null : (Handoff::REASON_LABELS[$handoff] ?? 'perlu bantuan'),
            'catalog_hits' => $decision['catalog_hits'] ?? [],
            'target' => $result['read']['target'],
            'tone' => $result['read']['tone'],
            'min_confidence' => Settings::minConfidence(),
            'message' => $text,
            'branch' => ['slug' => $inbound->branch->slug, 'name' => $inbound->branch->name, 'mode' => $inbound->branch->mode],
        ];
    }

    /**
     * A stored DM as the bot would read it now: the customer's trailing messages, and what came before.
     * When Tebar cannot be read, the stored text alone is tried.
     *
     * @return array{0: string, 1: list<array{from: string, text: string}>}
     */
    private function unanswered(Inbound $inbound, string $stored): array
    {
        try {
            $messages = $this->tebar->forProfile($inbound->branch->tebar_profile_id)->conversation((string) $inbound->conversation_id)['messages'];
        } catch (Throwable) {
            return [$stored, []];
        }

        $pending = [];

        foreach (array_reverse($messages) as $message) {
            if (($message['direction'] ?? null) !== 'in') {
                break;
            }

            array_unshift($pending, $message);
        }

        $history = [];

        foreach (array_slice($messages, 0, count($messages) - count($pending)) as $message) {
            if (filled($message['text'] ?? null)) {
                $history[] = ['from' => ($message['direction'] ?? null) === 'in' ? 'pelanggan' : 'Pitcar', 'text' => (string) $message['text']];
            }
        }

        return [trim(collect($pending)->pluck('text')->filter()->implode("\n")) ?: $stored, $history];
    }

    /**
     * The other comments of the same post, oldest first, each with what Pitcar answered.
     *
     * @return list<array<string, mixed>>
     */
    private function others(Inbound $inbound): array
    {
        $post = $inbound->context['post_permalink'] ?? null;

        if (blank($post)) {
            return [];
        }

        return Inbound::query()
            ->where('kind', Inbound::COMMENT)->where('branch_id', $inbound->branch_id)->where('id', '!=', $inbound->id)
            ->where('context->post_permalink', $post)
            ->with(['replies' => fn ($q) => $q->whereNotNull('sent_at')->whereIn('action', [Reply::BALAS, Reply::MANUAL])->latest('id')])
            ->latest('received_at')->limit(self::NEIGHBOURS)->get()->reverse()
            ->map(fn (Inbound $other) => [
                'id' => $other->id,
                'author' => $other->author_username,
                'text' => str((string) $other->text)->limit(300)->toString(),
                'at' => $other->received_at?->toIso8601String(),
                'answer' => $other->replies->first()?->text,
            ])->values()->all();
    }

    /**
     * The branch's own recent posts, for a person to pick captions from.
     *
     * @return array{posts: list<array<string, mixed>>}
     */
    public function posts(Branch $branch, bool $fresh = false): array
    {
        try {
            return ['posts' => $this->content->recent($branch, $fresh)];
        } catch (Throwable $e) {
            Log::warning('csbot.posts_failed', ['branch' => $branch->slug, 'error' => $e->getMessage()]);

            throw new DeskError('Postingan cabang tidak bisa dibaca dari Tebar sekarang. Coba lagi sebentar.', 503, 'tebar_error');
        }
    }

    private function close(Inbound $inbound, string $actor): void
    {
        $inbound->handoff()->whereNull('resolved_at')->update(['resolved_at' => now(), 'resolved_by_name' => $actor]);
    }

    private function why(Inbound $inbound, TebarError $e): string
    {
        $message = mb_strtolower($e->getMessage());

        return match (true) {
            str_contains($message, 'object_not_found') => 'Komentarnya sudah tidak ada di '.ucfirst((string) $inbound->platform).' (dihapus atau disembunyikan).',
            str_contains($message, 'window') => 'Jendela balas DM 24 jam sudah tertutup; pelanggan harus menulis lagi dulu.',
            $e->temporary => 'Tebar sedang sibuk. Coba lagi sebentar.',
            default => 'Tebar menolak: '.str($e->getMessage())->limit(160),
        };
    }

    /** @param  list<string>|null  $scope */
    private function scoped(?array $scope): Builder
    {
        return Inbound::query()->when($scope !== null, fn (Builder $q) => $q->whereHas('branch', fn (Builder $b) => $b->whereIn('slug', $scope)));
    }

    private function tab(Builder $query, string $tab): Builder
    {
        return match ($tab) {
            // Waiting for a person: handed over and still open, or a send that failed.
            'perlu' => $query->where(fn (Builder $q) => $q
                ->where(fn (Builder $w) => $w->whereIn('status', [Inbound::HANDED_OFF, Inbound::REPLIED, Inbound::DRAFTED])->whereHas('handoff', fn (Builder $h) => $h->whereNull('resolved_at')))
                ->orWhere('status', Inbound::FAILED)),
            'draf' => $query->where('status', Inbound::DRAFTED),
            'dibalas' => $query->where('status', Inbound::REPLIED),
            default => $query,
        };
    }

    /** @param  list<string>|null  $scope */
    private function find(?array $scope, int $id): Inbound
    {
        $inbound = $this->scoped($scope)->with(['branch', 'latestReply', 'handoff'])->find($id);

        if ($inbound === null) {
            throw new DeskError('Pesan tidak ditemukan di cabang ini.', 404, 'not_found');
        }

        return $inbound;
    }

    /** @return array<string, mixed> */
    private function row(Inbound $inbound): array
    {
        $handoff = $inbound->handoff;

        return [
            'id' => $inbound->id,
            'branch' => ['slug' => $inbound->branch->slug, 'name' => $inbound->branch->name],
            'kind' => $inbound->kind,
            'platform' => $inbound->platform,
            'account' => $inbound->account_username,
            'author' => $inbound->author_username,
            'author_name' => $inbound->author_name,
            'text' => (string) $inbound->text,
            'received_at' => $inbound->received_at?->toIso8601String(),
            'status' => $inbound->status,
            'skip_reason' => $inbound->skip_reason,
            'permalink' => $inbound->context['post_permalink'] ?? null,
            'post' => $inbound->isComment() ? str((string) ($inbound->context['post_text'] ?? ''))->squish()->limit(90)->toString() : '',
            'limit' => ReplyGuard::limit($inbound->kind, $inbound->platform),
            'handoff' => $handoff === null ? null : [
                'reason' => $handoff->reason,
                'label' => $handoff->reasonLabel(),
                'summary' => $handoff->summary,
                'resolved_at' => $handoff->resolved_at?->toIso8601String(),
                'resolved_by' => $handoff->resolved_by_name,
            ],
            'last' => $inbound->latestReply === null ? null : $this->sent($inbound->latestReply),
        ];
    }

    /** @return array<string, mixed> */
    private function sent(Reply $reply): array
    {
        return [
            'id' => $reply->id,
            'action' => $reply->action,
            'text' => $reply->text,
            'reason' => $reply->reason,
            'category' => $reply->category,
            'confidence' => $reply->confidence,
            'model' => $reply->model,
            'mode' => $reply->mode,
            'sent_at' => $reply->sent_at?->toIso8601String(),
            'sent_by' => $reply->sent_by,
            'error' => $reply->error,
            'catalog_hits' => $reply->catalog_hits ?? [],
            'at' => $reply->created_at?->toIso8601String(),
        ];
    }
}
