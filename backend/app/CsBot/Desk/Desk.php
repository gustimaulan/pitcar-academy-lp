<?php

namespace App\CsBot\Desk;

use App\CsBot\Brain\ReplyGuard;
use App\CsBot\Models\Branch;
use App\CsBot\Models\Handoff;
use App\CsBot\Models\Inbound;
use App\CsBot\Models\Reply;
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

    public function __construct(private TebarClient $tebar) {}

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
                'post' => str((string) ($context['post_text'] ?? ''))->limit(600)->toString(),
                'parent' => filled($context['parent_text'] ?? null)
                    ? ['author' => $context['parent_author'] ?? null, 'text' => $context['parent_text']]
                    : null,
            ]];
        }

        // A DM is read as it is now: the customer may have written again, or a colleague may have answered in the app.
        try {
            $live = $this->tebar->forProfile($inbound->branch->tebar_profile_id)->conversation((string) $inbound->conversation_id);
        } catch (Throwable $e) {
            return $out + ['thread' => ['messages' => [], 'error' => 'Riwayat percakapan tidak bisa dibaca dari Tebar sekarang.']];
        }

        $expires = $live['conversation']['window_expires_at'] ?? null;

        return $out + ['thread' => [
            'messages' => array_map(fn ($m) => [
                'from' => ($m['direction'] ?? '') === 'in' ? 'customer' : 'us',
                'text' => (string) ($m['text'] ?? ''),
                'media' => ! empty($m['attachments']),
                'at' => $m['sent_at'] ?? null,
            ], $live['messages']),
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

                throw new DeskError('Balasan tidak terkirim. '.$this->why($inbound, $e), 502, 'send_failed');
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
            'open' => Handoff::where('branch_id', $branch->id)->whereNull('resolved_at')->count(),
        ];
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
                ->where(fn (Builder $w) => $w->where('status', Inbound::HANDED_OFF)->whereHas('handoff', fn (Builder $h) => $h->whereNull('resolved_at')))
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
            'mode' => $reply->mode,
            'sent_at' => $reply->sent_at?->toIso8601String(),
            'sent_by' => $reply->sent_by,
            'error' => $reply->error,
            'at' => $reply->created_at?->toIso8601String(),
        ];
    }
}
