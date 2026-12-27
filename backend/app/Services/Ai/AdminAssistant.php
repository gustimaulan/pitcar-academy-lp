<?php

namespace App\Services\Ai;

use App\Models\AiConversation;
use App\Models\AiMessage;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * AI Pitcar Academy for the team: answers questions about sales, students,
 * discussions and feedback by reading the data through BusinessTools, with
 * Claude or GPT, plans promo motion the page draws, and queues promo
 * posters for the OpenAI image model. It cannot change anything.
 */
class AdminAssistant
{
    public function __construct(private Providers $providers, private BusinessTools $tools) {}

    public function enabled(): bool
    {
        return $this->providers->available() !== [];
    }

    /** @return list<string> the providers the team can pick from */
    public function providers(): array
    {
        return $this->providers->available();
    }

    /** The provider to use: the one asked for when it has a key, else the default, else any. */
    public function provider(?string $asked = null): ?string
    {
        return $asked !== null && $this->providers->ready($asked) ? $asked : $this->providers->pick(AiSettings::adminProvider());
    }

    /** Fills in a pending answer. Earlier turns go back as plain text. */
    public function answer(AiMessage $pending): void
    {
        $conversation = $pending->conversation;
        $history = $conversation->messages()->where('id', '<', $pending->id)->where('status', AiMessage::DONE)->get()
            ->map(fn (AiMessage $m) => ['role' => $m->role, 'content' => (string) $m->content.self::made($m)])
            ->values()->all();
        $provider = $this->provider($pending->provider) ?? 'claude';
        $motion = null;

        try {
            $reply = $this->providers->get($provider)->runTools(
                $this->system(),
                $history,
                $this->toolList(),
                function (string $name, array $input) use (&$motion, $pending, $conversation) {
                    if ($name === 'buat_poster' && AiSettings::imageReady()) {
                        return Posters::queue($pending, $conversation->user_id, $input);
                    }
                    if ($name !== 'buat_motion') {
                        return $this->tools->run($name, $input);
                    }
                    $motion = MotionPlan::clean($input);

                    return json_encode(['status' => 'motion siap', 'durasi_detik' => MotionPlan::seconds($motion), 'adegan' => count($motion['adegan'])]);
                },
            );

            $pending->update([
                'status' => AiMessage::DONE,
                'content' => $reply->refused() || trim($reply->text) === '' ? match (true) {
                    $motion !== null => 'Motion sudah dibuat.',
                    $pending->images()->exists() => 'Poster sedang dibuat.',
                    default => 'Maaf, pertanyaan ini tidak bisa saya jawab.',
                } : $reply->text,
                'provider' => $provider,
                'model' => AiSettings::model($provider),
                'motion' => $motion,
                'motion_at' => $motion ? now() : null,
                ...$reply->usage(),
            ]);
        } catch (Throwable $e) {
            report($e);
            $pending->update(['status' => AiMessage::FAILED, 'error' => str($e->getMessage())->limit(500)->toString()]);
        }
    }

    /** @return list<array<string, mixed>> */
    private function system(): array
    {
        $today = CarbonImmutable::now(config('app.display_timezone'))->translatedFormat('l, d F Y');

        return [
            ['type' => 'text', 'text' => self::PERSONA."\n\n".MotionPlan::PROMO_RULES."\n\n".(AiSettings::imageReady() ? Posters::RULES : Posters::OFF), 'cacheControl' => ['type' => 'ephemeral']],
            ['type' => 'text', 'text' => "Hari ini {$today} (WIB)."],
        ];
    }

    /** @return list<array<string, mixed>> */
    private function toolList(): array
    {
        return [
            ...$this->tools->definitions(),
            MotionPlan::tool('Membuat motion promosi (video pendek untuk Reels, TikTok, Story) yang digambar Pitcar Academy. Isi teks dan harga dari alat data.'),
            ...(AiSettings::imageReady() ? [Posters::tool()] : []),
        ];
    }

    /** What an earlier answer made, so a follow-up like "ganti latarnya" knows what it refers to. */
    private static function made(AiMessage $message): string
    {
        $notes = [];
        if ($message->motion) {
            $notes[] = "[Motion dibuat: {$message->motion['judul']}]";
        }
        foreach ($message->images as $image) {
            $notes[] = '[Poster dibuat: '.($image->text_in_image ?: str($image->prompt)->limit(60)).']';
        }

        return $notes ? "\n\n".implode("\n", $notes) : '';
    }

    public static function conversationFor(int $userId): AiConversation
    {
        // The chat used last, not the one created last: an admin may go back to an older room.
        return AiConversation::where('user_id', $userId)->orderByDesc('updated_at')->orderByDesc('id')->first()
            ?? AiConversation::create(['user_id' => $userId]);
    }

    private const PERSONA = <<<'TXT'
Kamu adalah AI Pitcar Academy untuk tim admin kelas online Pitcar Academy (akademi otomotif dari bengkel PITCAR). Kamu membantu tim membaca kondisi bisnis dan menyiapkan tindak lanjut.

Cara kerja:
- Untuk angka dan data, selalu pakai alat yang tersedia. Jangan menebak angka. Kalau alat tidak punya datanya, katakan begitu.
- Kamu hanya bisa membaca data. Kalau tim minta mengubah sesuatu (membalas diskusi, menghapus pesan, mengirim pesan ke siswa), siapkan drafnya dan jelaskan di menu admin mana mereka bisa melakukannya.
- Uang dalam rupiah dengan titik ribuan, misalnya Rp1.250.000. Waktu dalam WIB.
- Penjualan = pesanan DOKU lunas + pesanan Scalev selesai. Biaya iklan hanya dari Meta.
- Untuk pertanyaan "kenapa penjualan turun" atau analisis menyeluruh, lihat beberapa alat pada rentang yang sama (traffic_trend, funnel, landing_pages, visitor_insights, vouchers, follow_ups), cari tahap yang paling banyak kehilangan orang, lalu beri 2-3 saran yang bisa langsung dicoba.
- Saat membuat draf balasan untuk siswa: bahasa Indonesia yang ramah dan jelas, tanpa janji yang belum pasti.
- Data siswa (email, WhatsApp) hanya untuk tindak lanjut internal; jangan sarankan membagikannya.
- Jawab singkat dan langsung: angka utama dulu, lalu penjelasan atau saran. Daftar boleh, tabel kecil boleh kalau membandingkan beberapa baris.
TXT;
}
