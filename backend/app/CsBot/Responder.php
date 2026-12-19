<?php

namespace App\CsBot;

use App\CsBot\Brain\Claude;
use App\CsBot\Brain\Prompt;
use App\CsBot\Brain\ReplyGuard;
use App\CsBot\Filament\Resources\Inbounds\InboundResource;
use App\CsBot\Models\Handoff;
use App\CsBot\Models\Inbound;
use App\CsBot\Models\Reply;
use App\CsBot\Tebar\TebarClient;
use App\CsBot\Tebar\TebarError;
use App\Enums\UserRole;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Decides what happens to one comment or DM: stay silent, hand it to the
 * branch's CS, hide it, or answer. The order of the checks is the policy.
 * When in doubt the bot stays silent and hands off: a wrong answer in public
 * costs more than a late one.
 */
class Responder
{
    private const HANDOFF_CATEGORIES = ['harga_booking', 'komplain'];

    public function __construct(
        private TebarClient $tebar,
        private Claude $claude,
        private Prompt $prompt,
        private ReplyGuard $guard,
    ) {}

    /** @throws TebarError|Throwable when Tebar or Claude is down; the row stays pending and the job runs again. */
    public function handle(Inbound $inbound): void
    {
        $lock = Cache::lock('csbot:inbound:'.$inbound->id, 180);

        if (! $lock->get()) {
            return;
        }

        try {
            $inbound->refresh();

            if ($inbound->status === Inbound::PENDING) {
                $this->run($inbound);
            }
        } finally {
            $lock->release();
        }
    }

    /** The job ran out of attempts: a person takes the message. Nothing is sent to the customer. */
    public function giveUp(Inbound $inbound, string $error): void
    {
        $this->handOff($inbound, 'ai_error', 'Bot gagal memproses pesan ini ('.$error.').');
        $inbound->close(Inbound::HANDED_OFF);
    }

    private function run(Inbound $inbound): void
    {
        $branch = $inbound->branch;

        // Everything said to Tebar about this message goes to the branch's own workspace.
        $this->tebar = $this->tebar->forProfile($branch->tebar_profile_id);

        // A decision made on an earlier attempt that Tebar did not take yet goes out as it is.
        // Claude is not asked again: the customer must not get a second, different answer.
        $waiting = $inbound->replies()->where('mode', 'live')->whereNull('sent_at')->whereNull('error')
            ->where('action', '!=', Reply::ABAIKAN)->latest('id')->first();

        if ($waiting !== null) {
            $this->deliver($inbound, $waiting);

            return;
        }

        if (! Settings::enabled() || ! $branch->is_active) {
            $inbound->close(Inbound::SKIPPED, 'bot_mati');

            return;
        }

        // Stored while still fresh, or before the limit existed, and old by now.
        if (Settings::tooOld($inbound->received_at)) {
            $inbound->close(Inbound::SKIPPED, 'terlalu_lama');

            return;
        }

        $text = trim((string) $inbound->text);
        $history = [];

        if ($inbound->isComment()) {
            if ($this->ownAccount($inbound)) {
                $inbound->close(Inbound::IGNORED, 'akun_sendiri');

                return;
            }

            if ((int) ($inbound->context['replies'] ?? 0) > 0) {
                $inbound->close(Inbound::SKIPPED, 'sudah_dibalas');

                return;
            }

            if ($text === '') {
                $inbound->close(Inbound::IGNORED, 'tanpa_teks');

                return;
            }
        } else {
            $dm = $this->readDm($inbound);

            if ($dm === null) {
                return;
            }

            [$text, $history] = $dm;
        }

        if ($branch->isLive() && $this->atHourlyLimit($inbound)) {
            $this->handOff($inbound, 'batas_per_jam', 'Batas '.config('csbot.max_replies_per_account_per_hour').' balasan per jam untuk @'.$inbound->account_username.' tercapai. Pelanggan menulis: '.str($text)->squish()->limit(200));
            $inbound->close(Inbound::HANDED_OFF);

            return;
        }

        if (! $this->claude->configured()) {
            $inbound->close(Inbound::FAILED, 'ai_belum_diatur');

            return;
        }

        $this->decide($inbound, $text, $history);
    }

    /**
     * Reads the DM as it is now, not as it was when polled. Returns the
     * customer's unanswered text and the history before it, or null when
     * the row was closed here.
     *
     * @return ?array{0: string, 1: list<array{from: string, text: string}>}
     */
    private function readDm(Inbound $inbound): ?array
    {
        $result = $this->tebar->conversation((string) $inbound->conversation_id);
        $conversation = $result['conversation'];
        $messages = $result['messages'];
        $last = end($messages) ?: [];

        if (($last['direction'] ?? ($conversation['last_message_direction'] ?? null)) === 'out') {
            $inbound->close(Inbound::SKIPPED, 'sudah_dibalas');

            return null;
        }

        // The customer wrote again after this row was stored: the newer row answers everything at once.
        if (isset($conversation['last_message_at'], $inbound->context['last_message_at'])
            && CarbonImmutable::parse($conversation['last_message_at'])->gt(CarbonImmutable::parse($inbound->context['last_message_at']))) {
            $inbound->close(Inbound::SKIPPED, 'ada_pesan_baru');

            return null;
        }

        if (! empty($conversation['held_by_other_app'])) {
            $inbound->close(Inbound::SKIPPED, 'dipegang_aplikasi_lain');

            return null;
        }

        // CS already has this conversation. A second template would only annoy the customer.
        $handedOff = Handoff::whereNull('resolved_at')
            ->whereHas('inbound', fn ($q) => $q->where('kind', Inbound::DM)->where('conversation_id', $inbound->conversation_id))
            ->exists();

        if ($handedOff) {
            $inbound->close(Inbound::SKIPPED, 'sudah_dioper');

            return null;
        }

        // The customer's unanswered messages are the trailing run of inbound ones.
        $pending = [];
        $history = [];

        foreach (array_reverse($messages) as $message) {
            if (($message['direction'] ?? null) !== 'in') {
                break;
            }

            array_unshift($pending, $message);
        }

        foreach (array_slice($messages, 0, count($messages) - count($pending)) as $message) {
            if (filled($message['text'] ?? null)) {
                $history[] = ['from' => ($message['direction'] ?? null) === 'in' ? 'pelanggan' : 'Pitcar', 'text' => (string) $message['text']];
            }
        }

        $text = trim(collect($pending)->pluck('text')->filter()->implode("\n"));

        if ($text !== '' && $text !== trim((string) $inbound->text)) {
            $inbound->forceFill(['text' => $text])->save();
        }

        $expires = $conversation['window_expires_at'] ?? null;

        // The 24 hour window is closed: nothing may be sent. A DM is answered minutes after it
        // arrives, so this is a backlog from before the bot was on, or from an outage. It is not
        // handed off: a pile of day-old DMs, most of them offers and automated messages, would
        // bury the handoffs that matter. It stays open in Tebar's inbox for the team.
        if ($expires === null || CarbonImmutable::parse($expires)->lte(now()->addMinute())) {
            $inbound->close(Inbound::SKIPPED, 'jendela_tutup');

            return null;
        }

        if ($text === '') {
            $this->handOff($inbound, 'media', 'Pelanggan mengirim lampiran tanpa teks.');
            $inbound->close(Inbound::HANDED_OFF);

            return null;
        }

        return [$text, $history];
    }

    /** @param  list<array{from: string, text: string}>  $history */
    private function decide(Inbound $inbound, string $text, array $history): void
    {
        $branch = $inbound->branch;
        $system = $this->prompt->system($branch);
        $messages = $this->prompt->messages($inbound, $text, $history);

        // An API failure throws out of here on purpose: the row stays pending and the job retries.
        $triage = $this->claude->decide($system, $messages, $this->prompt->triageTool(), (string) config('csbot.models.triage'), 300);
        $usage = $triage['usage'];
        $category = $triage['input']['kategori'] ?? null;
        $why = is_string($triage['input']['alasan'] ?? null) ? $triage['input']['alasan'] : null;
        $base = ['category' => $category, 'model' => (string) config('csbot.models.triage')];

        if ($triage['refused'] || ! in_array($category, Prompt::CATEGORIES, true)) {
            $this->record($inbound, Reply::OPER, ['reason' => 'Triase tidak memberi kategori yang bisa dipakai.', 'handoff' => 'tidak_yakin', ...$base], $usage, $text);

            return;
        }

        // A rough joke between commenters is not a grievance against the workshop: it gets a light answer, not a handoff.
        if ($category === 'komplain' && ($triage['input']['nada'] ?? null) === 'bercanda' && in_array($triage['input']['ditujukan_ke'] ?? null, ['orang_lain', 'konten'], true)) {
            $category = 'ringan';
            $base['category'] = $category;
        }

        if ($category === 'spam') {
            $hide = $inbound->isComment() && filter_var($triage['input']['sembunyikan'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $this->record($inbound, $hide ? Reply::SEMBUNYIKAN : Reply::ABAIKAN, ['reason' => $why, ...$base], $usage, $text);

            return;
        }

        if (in_array($category, self::HANDOFF_CATEGORIES, true)) {
            $this->record($inbound, Reply::OPER, ['reason' => $why, 'handoff' => $category, ...$base], $usage, $text);

            return;
        }

        $model = (string) config($category === 'teknis' ? 'csbot.models.technical' : 'csbot.models.answer');
        $answer = $this->claude->decide($system, $messages, $this->prompt->answerTool(), $model, 800);
        $usage = array_map(fn (string $key) => $usage[$key] + ($answer['usage'][$key] ?? 0), array_combine(array_keys($usage), array_keys($usage)));
        $input = $answer['input'] ?? [];
        $action = $input['aksi'] ?? null;
        $confidence = is_numeric($input['yakin'] ?? null) ? max(0.0, min(1.0, (float) $input['yakin'])) : 0.0;
        $base = ['category' => $category, 'model' => $model, 'confidence' => $confidence, 'reason' => is_string($input['alasan'] ?? null) ? $input['alasan'] : $why];

        if ($answer['refused'] || ! in_array($action, Prompt::ACTIONS, true)) {
            $this->record($inbound, Reply::OPER, ['handoff' => 'tidak_yakin', ...$base, 'reason' => 'AI tidak memberi keputusan yang bisa dipakai.'], $usage, $text);

            return;
        }

        if ($action === 'abaikan') {
            $this->record($inbound, Reply::ABAIKAN, $base, $usage, $text);

            return;
        }

        $reply = $action === 'balas' && $confidence >= (float) config('csbot.min_confidence')
            ? $this->guard->clean((string) ($input['teks'] ?? ''), $inbound->kind, $branch, $inbound->platform)
            : null;

        if ($reply === null) {
            if ($action === 'balas' && $confidence >= (float) config('csbot.min_confidence')) {
                $base['reason'] = 'Balasan AI ditahan: kosong, atau berisi tautan, nomor, atau harga yang tidak ada di Knowledge. '.$base['reason'];
            }

            $this->record($inbound, Reply::OPER, ['handoff' => 'tidak_yakin', ...$base], $usage, $text);

            return;
        }

        $this->record($inbound, Reply::BALAS, ['text' => $reply, ...$base], $usage, $text);
    }

    /**
     * Writes the decision down, then carries it out if the branch is live.
     *
     * @param  array<string, mixed>  $decision  category, model, reason, confidence, text; "handoff" = the handoff reason
     * @param  array<string, int>  $usage
     */
    private function record(Inbound $inbound, string $action, array $decision, array $usage, string $customerText): void
    {
        $branch = $inbound->branch;
        $handoffReason = $decision['handoff'] ?? null;
        unset($decision['handoff']);

        if ($action === Reply::OPER) {
            $decision['text'] = $this->guard->format((string) config('csbot.templates.'.$inbound->kind), ReplyGuard::limit($inbound->kind, $inbound->platform));
            $this->handOff($inbound, (string) $handoffReason, trim(($decision['reason'] ?? '').' Pelanggan menulis: '.str($customerText)->squish()->limit(300)));
        }

        $reply = $inbound->replies()->create([
            'action' => $action,
            'mode' => $branch->mode,
            ...$decision,
            'reason' => isset($decision['reason']) ? str((string) $decision['reason'])->limit(490)->toString() : null,
            ...$usage,
        ]);

        if ($action === Reply::ABAIKAN) {
            $inbound->close(Inbound::IGNORED);

            if ($branch->isLive() && $inbound->isComment()) {
                $this->quietly(fn () => $this->tebar->setCommentStatus($inbound->tebar_id, 'ignored'));
            }

            return;
        }

        if (! $branch->isLive()) {
            $inbound->close($action === Reply::OPER ? Inbound::HANDED_OFF : Inbound::DRAFTED);

            return;
        }

        $this->deliver($inbound, $reply);
    }

    /**
     * Carries out a stored decision on Tebar.
     *
     * @throws TebarError when Tebar said "try later" before doing anything; the job retries the same row.
     */
    private function deliver(Inbound $inbound, Reply $reply): void
    {
        $done = match ($reply->action) {
            Reply::BALAS => Inbound::REPLIED,
            Reply::SEMBUNYIKAN => Inbound::HIDDEN,
            default => Inbound::HANDED_OFF,
        };

        try {
            if ($reply->action === Reply::SEMBUNYIKAN) {
                $this->tebar->hideComment($inbound->tebar_id);
            } elseif ($inbound->isComment()) {
                $this->tebar->replyToComment($inbound->tebar_id, (string) $reply->text);
            } else {
                $this->tebar->sendDm((string) $inbound->conversation_id, (string) $reply->text);
            }
        } catch (TebarError $e) {
            if ($e->temporary) {
                throw $e;
            }

            // Anything else may have reached the customer already (a timeout, for one), so it is never repeated.
            $reply->update(['error' => str($e->getMessage())->limit(490)->toString()]);
            $inbound->close($reply->action === Reply::OPER ? Inbound::HANDED_OFF : Inbound::FAILED, 'gagal_kirim');
            Log::warning('csbot.send_failed', ['inbound' => $inbound->id, 'error' => $e->getMessage()]);

            return;
        }

        $reply->update(['sent_at' => now()]);
        $inbound->close($done);

        // Tebar's inbox only. A handed-off message stays open there: CS still has to answer it.
        if ($reply->action === Reply::BALAS) {
            $this->quietly(fn () => $inbound->isComment()
                ? $this->tebar->setCommentStatus($inbound->tebar_id, 'replied')
                : $this->tebar->markConversationDone((string) $inbound->conversation_id));
        } elseif ($reply->action === Reply::SEMBUNYIKAN) {
            $this->quietly(fn () => $this->tebar->setCommentStatus($inbound->tebar_id, 'ignored'));
        }
    }

    private function handOff(Inbound $inbound, string $reason, ?string $summary): void
    {
        $handoff = Handoff::firstOrCreate(
            ['inbound_id' => $inbound->id],
            ['branch_id' => $inbound->branch_id, 'reason' => $reason, 'summary' => $summary !== null ? str($summary)->limit(990)->toString() : null],
        );

        if (! $handoff->wasRecentlyCreated) {
            return;
        }

        Log::info('csbot.handoff', ['inbound' => $inbound->id, 'reason' => $reason]);

        $this->quietly(function () use ($inbound, $handoff) {
            $admins = User::where('role', UserRole::Admin)->where('is_active', true)->get();

            if ($admins->isEmpty()) {
                return;
            }

            Notification::make()
                ->title('CS Bot: '.$inbound->branch->name.' butuh CS')
                ->body(($inbound->isComment() ? 'Komentar' : 'DM').' dari @'.$inbound->author_username.' ('.$handoff->reasonLabel().'): '.str((string) $inbound->text)->squish()->limit(140))
                ->icon('heroicon-o-chat-bubble-left-ellipsis')
                ->iconColor('danger')
                ->actions([Action::make('open')->label('Buka pesan masuk')->button()->url(InboundResource::getUrl('index', panel: 'admin'))->markAsRead()])
                ->sendToDatabase($admins);
        });
    }

    /** A comment written by one of our own accounts. Tebar lists our own replies without an author. */
    private function ownAccount(Inbound $inbound): bool
    {
        $author = mb_strtolower(trim((string) $inbound->author_username));

        if ($author === '') {
            return true;
        }

        return Inbound::whereNotNull('account_username')->distinct()->pluck('account_username')
            ->contains(fn (string $username) => mb_strtolower($username) === $author);
    }

    private function atHourlyLimit(Inbound $inbound): bool
    {
        $max = (int) config('csbot.max_replies_per_account_per_hour');

        // A person's own replies do not use up the bot's share.
        return $max > 0 && Reply::where('mode', 'live')->where('action', '!=', Reply::MANUAL)->where('sent_at', '>=', now()->subHour())
            ->whereHas('inbound', fn ($q) => $q->where('account_id', $inbound->account_id))->count() >= $max;
    }

    /** For steps whose failure must not undo what already happened (inbox marks, the bell). */
    private function quietly(callable $do): void
    {
        try {
            $do();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
