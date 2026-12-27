<?php

namespace App\Services\Ai;

use App\Jobs\GenerateAiImage;
use App\Models\AiImage;
use App\Models\AiMessage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Promo posters from the OpenAI image model. The team's AI calls buat_poster;
 * the poster is made on the queue worker (about a minute) and shown in the
 * chat. The Pitcar Academy wordmark is not drawn by the model, which misspells
 * logos: the page stamps it in the corner the prompt keeps clear.
 */
final class Posters
{
    public const SIZES = ['persegi' => '1024x1024', 'potret' => '1024x1536', 'lanskap' => '1536x1024'];

    /** At most this many posters in one answer. */
    public const PER_ANSWER = 2;

    private const BRAND = 'Desain untuk Pitcar Academy, akademi otomotif dari bengkel mobil PITCAR di Indonesia. '
        .'Warna: merah #CC0000, hitam #0A0A0A, putih. Kesan bengkel profesional: tegas, bersih, sudut tegas, satu fokus utama, '
        .'ruang kosong cukup, mudah dibaca di layar HP. Judul dalam huruf kondensed tebal kapital. '
        .'Semua teks berbahasa Indonesia dan dieja persis seperti teks yang diberikan; jangan menambah teks lain, harga, '
        .'nomor telepon, alamat, logo, atau nama merek apa pun. Mobil, bengkel, alat, dan orang tampak nyata dan profesional, '
        .'bukan kartun, kecuali diminta.';

    private const LOGO_SPACE = 'Kosongkan pojok kiri bawah (sekitar sepertiga lebar dan sepersepuluh tinggi gambar) '
        .'dari teks dan objek penting; logo ditempel di sana sesudahnya.';

    public const RULES = <<<'TXT'
Poster promosi dan gambar konten sosmed: pakai tool buat_poster. Ambil nama kelas, harga, dan voucher dari alat data; jangan mengarang harga, tanggal, syarat, nomor telepon, atau akun. Bila isi penawaran belum jelas, tanyakan singkat dalam satu pesan. Teks di gambar pendek: satu judul dan paling banyak dua baris. Setelah memanggil buat_poster, tulis caption sosmed siap salin (2-4 kalimat, ajakan daftar, 3-5 tagar) di bawah judul **Caption**. Poster muncul di percakapan sekitar satu menit kemudian.
TXT;

    public const OFF = 'Pembuatan poster belum aktif (kunci OpenAI atau model gambar belum diatur Admin di Pengaturan, AI Pitcar Academy). Bila diminta poster, sampaikan itu dan tetap bantu menulis teks dan caption-nya, atau tawarkan motion.';

    /** @return array<string, mixed> */
    public static function tool(): array
    {
        return [
            'name' => 'buat_poster',
            'description' => 'Membuat poster promosi atau gambar konten sosmed Pitcar Academy dengan model gambar OpenAI. Gambar dibuat di belakang dan muncul di percakapan sekitar satu menit kemudian.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'prompt' => ['type' => 'string', 'description' => 'Deskripsi visual lengkap: subjek, suasana, komposisi, gaya, letak teks. Tanpa teks promo (isi di teks).'],
                    'teks' => ['type' => 'string', 'description' => 'Teks persis yang tampil di gambar: judul dan paling banyak dua baris pendek.'],
                    'ukuran' => ['type' => 'string', 'enum' => array_keys(self::SIZES), 'description' => 'persegi = feed 1:1, potret = feed atau story 2:3, lanskap = banner'],
                    'pakai_logo' => ['type' => 'boolean', 'description' => 'Tempel wordmark Pitcar Academy di pojok kiri bawah (biasanya ya untuk promosi).'],
                ],
                'required' => ['prompt', 'teks', 'ukuran', 'pakai_logo'],
            ],
        ];
    }

    /**
     * Queues a poster for an answer. The result goes back to the model as JSON,
     * a refusal included, so it can tell the team in words.
     */
    public static function queue(AiMessage $answer, ?int $userId, array $input): string
    {
        $limit = AiSettings::imageDailyLimit();
        if ($limit > 0 && $userId !== null) {
            $used = AiImage::where('user_id', $userId)->where('status', '!=', AiImage::FAILED)->where('created_at', '>=', CarbonImmutable::now(config('app.display_timezone'))->startOfDay()->utc())->count();
            if ($used >= $limit) {
                return json_encode(['status' => 'ditolak', 'alasan' => "Batas {$limit} poster per orang hari ini sudah tercapai."]);
            }
        }
        if ($answer->images()->count() >= self::PER_ANSWER) {
            return json_encode(['status' => 'ditolak', 'alasan' => 'Paling banyak dua poster per jawaban.']);
        }
        $prompt = trim((string) ($input['prompt'] ?? ''));
        if ($prompt === '') {
            return json_encode(['status' => 'ditolak', 'alasan' => 'Deskripsi visual kosong.']);
        }

        $image = $answer->images()->create([
            'user_id' => $userId,
            'prompt' => str($prompt)->limit(3000, '')->toString(),
            'text_in_image' => str(trim((string) ($input['teks'] ?? '')))->limit(300, '')->toString() ?: null,
            'size' => self::SIZES[$input['ukuran'] ?? ''] ?? self::SIZES['persegi'],
            'use_logo' => (bool) ($input['pakai_logo'] ?? true),
            'model' => AiSettings::imageModel(),
            'quality' => AiSettings::imageQuality(),
        ]);
        GenerateAiImage::dispatch($image->id);

        return json_encode(['status' => 'poster sedang dibuat', 'ukuran' => $image->size]);
    }

    /** Runs on the worker. */
    public static function generate(AiImage $image, OpenAi $openai): void
    {
        $image->update(['status' => AiImage::RUNNING]);

        try {
            if (! AiSettings::imageReady()) {
                throw new RuntimeException('Kunci OpenAI atau model gambar belum diatur di Pengaturan.');
            }
            $prompt = $image->prompt."\n\n".self::BRAND;
            if ($image->text_in_image) {
                $prompt .= "\nTeks yang tampil di gambar, persis: \"{$image->text_in_image}\"";
            }
            if ($image->use_logo) {
                $prompt .= "\n".self::LOGO_SPACE;
            }
            $png = $openai->image($image->model ?: AiSettings::imageModel(), $prompt, $image->size, $image->quality ?: AiSettings::imageQuality());
            $path = "ai-images/{$image->id}.png";
            Storage::put($path, $png);
            $image->update(['status' => AiImage::DONE, 'path' => $path, 'error' => null]);
        } catch (\Throwable $e) {
            report($e);
            $image->update(['status' => AiImage::FAILED, 'error' => str($e->getMessage())->limit(280)->toString()]);
        }
    }
}
