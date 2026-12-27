<?php

namespace App\CsBot\Brain;

use App\CsBot\Models\CatalogItem;
use App\CsBot\Models\Inbound;
use App\CsBot\Models\Reply;
use App\CsBot\Settings;
use Closure;
use Illuminate\Support\Facades\Log;

/**
 * Reads one message and says what the bot would do with it. It stores nothing
 * and sends nothing, so the live bot and the try-out in Sokasistem share it:
 * what a person sees in the try-out is what a customer would get.
 */
class Decider
{
    private const HANDOFF_CATEGORIES = ['harga_booking', 'komplain'];

    /** Rows read from the catalog before the out-of-stock ones are dropped, so they cannot crowd out the rest. */
    private const SEARCH_ROWS = 50;

    /** Rows given to the model, which names at most three of them. */
    private const OFFERED_ROWS = 10;

    public function __construct(private Claude $claude, private Prompt $prompt, private ReplyGuard $guard, private Catalog $catalog) {}

    public function configured(): bool
    {
        return $this->claude->configured();
    }

    /**
     * @param  list<array{from: string, text: string}>  $history  earlier DM messages, oldest first
     * @param  ?string  $style  a style being tried out before it is saved
     * @return array{action: string, decision: array<string, mixed>, usage: array<string, int>, read: array{target: ?string, tone: ?string}}
     *                                                                                                                                       decision holds category, model, reason, confidence, text, and "handoff" (why it goes to a person)
     *
     * @throws \Throwable when the API is down: the caller decides whether to retry
     */
    public function decide(Inbound $inbound, string $text, array $history = [], ?string $style = null): array
    {
        $branch = $inbound->branch;
        $system = $this->prompt->system($branch, $style);
        $messages = $this->prompt->messages($inbound, $text, $history);

        // Odoo pushes every 2 hours; a day old means the push stopped, so act as without a catalog.
        $catalog = (int) $branch->catalog_count > 0 && $branch->catalog_at !== null && $branch->catalog_at->gt(now()->subHours(24));
        $triageModel = Settings::model('triage');
        $triage = $this->claude->decide($system, $messages, $this->prompt->triageTool($catalog), $triageModel, $catalog ? 700 : 500);
        $usage = $triage['usage'];
        $category = $triage['input']['kategori'] ?? null;
        $why = is_string($triage['input']['alasan'] ?? null) ? $triage['input']['alasan'] : null;
        $read = ['target' => $triage['input']['ditujukan_ke'] ?? null, 'tone' => $triage['input']['nada'] ?? null];
        $base = ['category' => $category, 'model' => $triageModel];
        // $usage is read when the result is built, after the answer call has been added to it.
        $out = function (string $action, array $decision, ?string $words = null) use (&$usage, $read, $inbound) {
            return [
                'action' => $action,
                'decision' => $action === Reply::OPER ? [...$decision, 'text' => $this->handoffText($inbound, $words)] : $decision,
                'usage' => $usage,
                'read' => $read,
            ];
        };

        if ($triage['refused'] || ! in_array($category, Prompt::categories($catalog), true)) {
            return $out(Reply::OPER, ['reason' => 'Triase tidak memberi kategori yang bisa dipakai.', 'handoff' => 'tidak_yakin', ...$base]);
        }

        // A joke about the post, or between commenters, is neither a grievance nor a price question,
        // even when it names a service or a product: it gets a light answer, not a handoff.
        if (in_array($category, [...self::HANDOFF_CATEGORIES, Prompt::PRODUCT], true) && $read['tone'] === 'bercanda' && in_array($read['target'], ['orang_lain', 'konten'], true)) {
            $category = 'ringan';
            $base['category'] = $category;
        }

        if ($category === 'spam') {
            $hide = $inbound->isComment() && filter_var($triage['input']['sembunyikan'] ?? false, FILTER_VALIDATE_BOOLEAN);

            return $out($hide ? Reply::SEMBUNYIKAN : Reply::ABAIKAN, ['reason' => $why, ...$base]);
        }

        if (in_array($category, self::HANDOFF_CATEGORIES, true)) {
            return $out(Reply::OPER, ['reason' => $why, 'handoff' => $category, ...$base], $this->words($triage['input']['balasan_oper'] ?? null));
        }

        if ($category === Prompt::PRODUCT) {
            return $this->product($inbound, $triage['input'], $system, $messages, $base, $why, $out, $usage);
        }

        $model = Settings::model($category === 'teknis' ? 'technical' : 'answer');
        $answer = $this->claude->decide($system, $messages, $this->prompt->answerTool(), $model, 800);
        $usage = $this->addUsage($usage, $answer['usage'] ?? []);
        $input = $answer['input'] ?? [];
        $action = $input['aksi'] ?? null;
        $words = $this->words($input['teks'] ?? null);
        $confidence = is_numeric($input['yakin'] ?? null) ? max(0.0, min(1.0, (float) $input['yakin'])) : 0.0;
        $base = ['category' => $category, 'model' => $model, 'confidence' => $confidence, 'reason' => is_string($input['alasan'] ?? null) ? $input['alasan'] : $why];

        if ($answer['refused'] || ! in_array($action, Prompt::ACTIONS, true)) {
            return $out(Reply::OPER, ['handoff' => 'tidak_yakin', ...$base, 'reason' => 'AI tidak memberi keputusan yang bisa dipakai.']);
        }

        if ($action === 'abaikan') {
            return $out(Reply::ABAIKAN, $base);
        }

        if ($action === 'oper_ke_cs') {
            return $out(Reply::OPER, ['handoff' => 'tidak_yakin', ...$base], $words);
        }

        $sure = $confidence >= Settings::minConfidence();
        $reply = $sure ? $this->guard->clean((string) $words, $inbound->kind, $branch, $inbound->platform) : null;

        if ($reply === null) {
            if ($sure) {
                $base['reason'] = 'Balasan AI ditahan: kosong, atau berisi tautan, nomor, atau harga yang tidak ada di Knowledge. '.$base['reason'];
            }

            // The words were meant as an answer, so they are not reused as the handoff sentence.
            return $out(Reply::OPER, ['handoff' => 'tidak_yakin', ...$base]);
        }

        return $out(Reply::BALAS, ['text' => $reply, ...$base]);
    }

    /**
     * A question about a product, answered from the branch catalog. A found price is sent
     * and the message still goes to the team ("kisaran_harga"): the exact fit is theirs to confirm.
     * Anything short of a checked answer goes to the team as a price question, as before catalogs.
     *
     * @param  array<string, mixed>  $input  what the triage returned
     * @param  list<array<string, mixed>>  $system
     * @param  list<array<string, mixed>>  $messages
     * @param  array<string, mixed>  $base  category and model
     * @param  array<string, int>  $usage  the caller's, so the answer call is counted in the result
     * @return array{action: string, decision: array<string, mixed>, usage: array<string, int>, read: array{target: ?string, tone: ?string}}
     */
    private function product(Inbound $inbound, array $input, array $system, array $messages, array $base, ?string $why, Closure $out, array &$usage): array
    {
        $branch = $inbound->branch;
        $handoffWords = $this->words($input['balasan_oper'] ?? null);
        $handOff = fn (string $reason, array $decision = []) => $out(
            Reply::OPER,
            ['handoff' => 'harga_booking', ...$base, ...$decision, 'reason' => $reason],
            $handoffWords,
        );

        $barang = $this->words($input['barang'] ?? null);

        if ($barang === null) {
            return $handOff($this->reason('Pertanyaan barang tanpa nama barang yang bisa dicari.', $why));
        }

        $needsCar = filter_var($input['perlu_mobil'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $mobil = $this->words($input['mobil'] ?? null);

        if ($needsCar && $mobil === null) {
            // Asked once already and still no car: a person takes it rather than asking again.
            if (filter_var($input['sudah_tanya_mobil'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                return $handOff($this->reason('Tipe mobil untuk '.$barang.' sudah ditanyakan tapi belum dijawab jelas.', $why));
            }

            $own = $this->words($input['tanya_mobil'] ?? null);
            $ask = ($own === null ? null : $this->guard->clean($own, $inbound->kind, $branch, $inbound->platform))
                ?? $this->guard->clean('Untuk mobil apa kak '.$barang.'-nya? Biar Mincar cek dulu ya 🙏', $inbound->kind, $branch, $inbound->platform);

            if ($ask === null) {
                return $handOff($this->reason('Pertanyaan tipe mobil untuk '.$barang.' tidak lolos pemeriksaan.', $why));
            }

            return $out(Reply::BALAS, ['text' => $ask, ...$base, 'confidence' => 1.0, 'reason' => $this->reason('Menanyakan tipe mobil untuk '.$barang.'.', $why)]);
        }

        $rows = $this->catalog::search($branch, $barang, $needsCar ? $mobil : null, self::SEARCH_ROWS)
            ->filter(fn (CatalogItem $row) => $row->in_stock)
            ->take(self::OFFERED_ROWS)
            ->values();

        if ($rows->isEmpty()) {
            $asked = $barang.($needsCar && $mobil !== null ? ' untuk '.$mobil : '');

            return $handOff($this->reason('Tidak ada produk dengan stok di katalog untuk '.$asked.'.', $why));
        }

        $model = Settings::model('answer');
        $answer = $this->claude->decide($system, $this->prompt->catalogMessages($messages, $rows), $this->prompt->catalogTool(), $model, 800);
        $usage = $this->addUsage($usage, $answer['usage'] ?? []);
        $answerInput = $answer['input'] ?? [];
        $confidence = is_numeric($answerInput['yakin'] ?? null) ? max(0.0, min(1.0, (float) $answerInput['yakin'])) : 0.0;
        $reason = is_string($answerInput['alasan'] ?? null) && trim($answerInput['alasan']) !== '' ? $answerInput['alasan'] : (string) $why;
        $answered = ['model' => $model, 'confidence' => $confidence];

        if ($answer['refused']) {
            return $handOff('AI tidak memberi jawaban katalog yang bisa dipakai.', $answered);
        }

        $words = $this->words($answerInput['teks'] ?? null);
        $sure = $confidence >= Settings::minConfidence();
        $reply = $sure && $words !== null
            ? $this->guard->clean($words, $inbound->kind, $branch, $inbound->platform, Catalog::facts($rows))
            : null;

        if ($reply === null) {
            if ($sure) {
                Log::info('csbot.catalog_held', ['inbound' => $inbound->id, 'branch' => $branch->id, 'rows' => $rows->pluck('product_id')->all()]);
                $reason = 'Jawaban katalog ditahan: kosong, atau berisi tautan, nomor, atau harga yang tidak ada di katalog atau Knowledge. '.$reason;
            }

            return $handOff(trim($reason), $answered);
        }

        return $out(Reply::BALAS, [
            'text' => $reply,
            ...$base,
            ...$answered,
            'reason' => $reason,
            'handoff' => 'kisaran_harga',
            'catalog_hits' => $rows->map(fn (CatalogItem $row) => ['id' => $row->product_id, 'name' => $row->name, 'price' => $row->price])->all(),
        ]);
    }

    private function reason(string $what, ?string $why): string
    {
        return trim($what.' '.$why);
    }

    /**
     * @param  array<string, int>  $usage
     * @param  array<string, int>  $more
     * @return array<string, int>
     */
    private function addUsage(array $usage, array $more): array
    {
        return array_map(fn (string $key) => $usage[$key] + ($more[$key] ?? 0), array_combine(array_keys($usage), array_keys($usage)));
    }

    /**
     * What the customer reads when the message goes to a person: the model's own
     * sentence when it passes the same fact check as an answer, else the fixed one.
     */
    private function handoffText(Inbound $inbound, ?string $words): string
    {
        $limit = ReplyGuard::limit($inbound->kind, $inbound->platform);
        $own = $words === null ? null : $this->guard->clean($words, $inbound->kind, $inbound->branch, $inbound->platform);

        return $own ?? $this->guard->format((string) config('csbot.templates.'.$inbound->kind), $limit);
    }

    private function words(mixed $text): ?string
    {
        return is_string($text) && trim($text) !== '' ? trim($text) : null;
    }
}
