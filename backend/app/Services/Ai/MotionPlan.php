<?php

namespace App\Services\Ai;

use InvalidArgumentException;

/**
 * A short motion video planned by the AI and drawn in the browser by
 * src/scripts/motion/render.js. The AI fills scenes, roles and entrances;
 * the look comes from the renderer, so every motion reads as Pitcar Academy
 * whichever model wrote it. Keep the enums here, the renderer, and the
 * "AI motion" section of DESIGN.md in step.
 */
final class MotionPlan
{
    public const FORMATS = ['story', 'feed', 'persegi'];

    public const BACKGROUNDS = ['malam', 'kertas', 'merah'];

    public const ROLES = ['judul', 'subjudul', 'angka', 'harga', 'label', 'kecil'];

    public const POSITIONS = ['atas', 'tengah', 'bawah'];

    public const ENTRANCES = ['naik', 'turun', 'kiri', 'kanan', 'zoom', 'pantul', 'ketik', 'pudar'];

    public const ACCENTS = ['tidak', 'garis', 'blok', 'kurung'];

    public const MOVES = ['diam', 'zoom_masuk', 'zoom_keluar', 'geser_kiri', 'geser_kanan'];

    public const TRANSITIONS = ['potong', 'pudar', 'geser', 'zoom'];

    /** Seconds of the closing card, the same as END in render.js. */
    public const END = 2.5;

    private const MAX_SCENES = 6;

    private const MAX_TEXTS = 4;

    private const MAX_SECONDS = 30.0;

    /** The tool the AI calls; every field required, so it works as a strict schema on Claude and GPT. */
    public static function tool(string $description): array
    {
        $text = [
            'type' => 'object',
            'properties' => [
                'isi' => ['type' => 'string', 'description' => 'Teks yang tampil. Pendek: judul maksimal 6 kata.'],
                'peran' => ['type' => 'string', 'enum' => self::ROLES, 'description' => 'judul besar huruf kapital, subjudul satu kalimat, angka untuk nomor langkah atau angka besar, harga untuk rupiah lengkap, label untuk poin singkat, kecil untuk syarat.'],
                'posisi' => ['type' => 'string', 'enum' => self::POSITIONS],
                'masuk' => ['type' => 'string', 'enum' => self::ENTRANCES, 'description' => 'Cara teks masuk.'],
                'tunda' => ['type' => 'number', 'description' => 'Detik sejak adegan mulai sampai teks ini masuk.'],
            ],
            'required' => ['isi', 'peran', 'posisi', 'masuk', 'tunda'],
        ];
        $scene = [
            'type' => 'object',
            'properties' => [
                'durasi' => ['type' => 'number', 'description' => 'Detik, 1,5 sampai 6.'],
                'teks' => ['type' => 'array', 'items' => $text],
                'aksen' => ['type' => 'string', 'enum' => self::ACCENTS, 'description' => 'garis di bawah judul, blok merah di belakang judul, kurung sudut di sekeliling teks tengah.'],
                'gerak_latar' => ['type' => 'string', 'enum' => self::MOVES],
                'transisi' => ['type' => 'string', 'enum' => self::TRANSITIONS, 'description' => 'Peralihan ke adegan berikutnya.'],
            ],
            'required' => ['durasi', 'teks', 'aksen', 'gerak_latar', 'transisi'],
        ];

        return [
            'name' => 'buat_motion',
            'description' => $description,
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'judul' => ['type' => 'string', 'description' => 'Nama motion, untuk nama berkas.'],
                    'format' => ['type' => 'string', 'enum' => self::FORMATS, 'description' => 'story 9:16 (Reels, TikTok, Story), feed 4:5, persegi 1:1.'],
                    'latar' => ['type' => 'string', 'enum' => self::BACKGROUNDS, 'description' => 'malam hitam, kertas putih, merah.'],
                    'adegan' => ['type' => 'array', 'items' => $scene],
                    'penutup' => [
                        'type' => 'object',
                        'properties' => [
                            'logo' => ['type' => 'boolean', 'description' => 'Tampilkan PITCAR ACADEMY di kartu penutup.'],
                            'ajakan' => ['type' => 'string', 'description' => 'Tombol ajakan, kosongkan bila tidak ada.'],
                            'kontak' => ['type' => 'string', 'description' => 'Situs atau kontak yang diberikan pengguna, kosongkan bila tidak ada.'],
                        ],
                        'required' => ['logo', 'ajakan', 'kontak'],
                    ],
                ],
                'required' => ['judul', 'format', 'latar', 'adegan', 'penutup'],
            ],
        ];
    }

    /**
     * The plan clamped to what the renderer can show: at most 6 scenes of
     * 1.5 to 6 seconds, 4 short texts each, 30 seconds in all, unknown
     * values replaced by defaults.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public static function clean(array $args): array
    {
        $scenes = [];
        $total = 0.0;

        foreach (array_slice((array) ($args['adegan'] ?? []), 0, self::MAX_SCENES) as $raw) {
            if (! is_array($raw)) {
                continue;
            }
            $duration = self::num($raw['durasi'] ?? 3, 1.5, 6.0, 3.0);
            if ($total + $duration > self::MAX_SECONDS) {
                break;
            }

            $texts = [];
            foreach ((array) ($raw['teks'] ?? []) as $t) {
                $words = is_array($t) ? trim(preg_replace('/\s+/u', ' ', (string) ($t['isi'] ?? ''))) : '';
                if ($words === '' || count($texts) >= self::MAX_TEXTS) {
                    continue;
                }
                $texts[] = [
                    'isi' => mb_substr($words, 0, 90),
                    'peran' => self::pick($t['peran'] ?? null, self::ROLES, 'subjudul'),
                    'posisi' => self::pick($t['posisi'] ?? null, self::POSITIONS, 'tengah'),
                    'masuk' => self::pick($t['masuk'] ?? null, self::ENTRANCES, 'naik'),
                    'tunda' => round(self::num($t['tunda'] ?? 0, 0, max(0, $duration - 0.6), 0), 2),
                ];
            }
            if ($texts === []) {
                continue;
            }

            $scenes[] = [
                'durasi' => round($duration, 2),
                'teks' => $texts,
                'aksen' => self::pick($raw['aksen'] ?? null, self::ACCENTS, 'tidak'),
                'gerak_latar' => self::pick($raw['gerak_latar'] ?? null, self::MOVES, 'diam'),
                'transisi' => self::pick($raw['transisi'] ?? null, self::TRANSITIONS, 'pudar'),
            ];
            $total += $duration;
        }

        if ($scenes === []) {
            throw new InvalidArgumentException('Motion butuh minimal satu adegan berisi teks.');
        }

        $end = is_array($args['penutup'] ?? null) ? $args['penutup'] : [];

        return [
            'judul' => mb_substr(trim((string) ($args['judul'] ?? '')), 0, 60) ?: 'Motion Pitcar Academy',
            'format' => self::pick($args['format'] ?? null, self::FORMATS, 'story'),
            'latar' => self::pick($args['latar'] ?? null, self::BACKGROUNDS, 'malam'),
            'adegan' => $scenes,
            'penutup' => [
                'logo' => (bool) ($end['logo'] ?? true),
                'ajakan' => mb_substr(trim((string) ($end['ajakan'] ?? '')), 0, 40),
                'kontak' => mb_substr(trim((string) ($end['kontak'] ?? '')), 0, 60),
            ],
        ];
    }

    /** Seconds the motion runs, closing card included. */
    public static function seconds(array $plan): float
    {
        $end = $plan['penutup'] ?? [];
        $hasEnd = ! empty($end['logo']) || ($end['ajakan'] ?? '') !== '' || ($end['kontak'] ?? '') !== '';

        return round(array_sum(array_column($plan['adegan'] ?? [], 'durasi')) + ($hasEnd ? self::END : 0), 1);
    }

    /** All the words in the motion, for screen readers and history. */
    public static function words(array $plan): string
    {
        $words = [];
        foreach ($plan['adegan'] ?? [] as $scene) {
            foreach ($scene['teks'] ?? [] as $t) {
                $words[] = $t['isi'];
            }
        }

        return implode('. ', array_filter([...$words, $plan['penutup']['ajakan'] ?? '', $plan['penutup']['kontak'] ?? '']));
    }

    private static function pick(mixed $value, array $allowed, string $fallback): string
    {
        return is_string($value) && in_array($value, $allowed, true) ? $value : $fallback;
    }

    private static function num(mixed $value, float $min, float $max, float $fallback): float
    {
        return is_numeric($value) ? min($max, max($min, (float) $value)) : $fallback;
    }

    /** How a promo motion is written, for the team's assistant. */
    public const PROMO_RULES = <<<'TXT'
Motion: kalau tim minta motion, video pendek, Reels, TikTok, Story, atau animasi promosi, panggil buat_motion. Motion digambar Pitcar Academy dengan gaya situs (hitam malam, kertas putih, atau merah; judul huruf kapital condensed), jadi kamu cukup menyusun adegan.
- Ambil harga, nama kelas, isi kelas, voucher, dan periode dari alat data (courses, vouchers, sales_summary). Jangan mengarang harga, tanggal, diskon, jumlah siswa, atau testimoni. Isi kontak hanya kalau tim menyebutkannya.
- Susunan: pengait (masalah atau hasil yang dicari calon siswa), lalu kelasnya, lalu isi atau manfaat sebagai label, lalu harga dengan peran harga, lalu syarat singkat, lalu penutup dengan ajakan.
- Total 8 sampai 15 detik, 2 sampai 5 adegan, maksimal 3 teks per adegan, judul maksimal 6 kata.
- Variasikan gaya masuk dan beri tunda bertahap 0,2 sampai 0,6 detik supaya teks terbaca berurutan. Pakai kurung untuk satu pesan utama, blok untuk pengait, garis untuk judul biasa.
- Setelah memanggil alat, tulis ringkasan isi motion dan caption siap salin di bawah judul **Caption**.
TXT;

    /** How an explainer motion is written, for the student's tutor. */
    public const LESSON_RULES = <<<'TXT'
Buat motion penjelasan singkat dari jawaban AI Pitcar Academy di bawah, untuk membantu siswa mengingat. Motion digambar dengan gaya Pitcar Academy, jadi kamu cukup menyusun adegan.
- Isi hanya dari jawaban dan materi kelas; jangan menambah angka spesifikasi, torsi, tekanan, atau kode kerusakan yang tidak ada di jawaban.
- Susunan: judul topik, lalu langkah atau bagian penting satu per adegan (peran angka untuk nomor langkah seperti 01, 02, lalu judul atau subjudul pendek), lalu satu adegan peringatan keselamatan bila jawabannya menyebutkannya, lalu penutup.
- Total 10 sampai 25 detik, 3 sampai 6 adegan, maksimal 3 teks per adegan, judul maksimal 6 kata, subjudul satu kalimat pendek.
- Format story, latar malam kecuali siswa minta lain. Penutup: logo true, ajakan kosong atau ajakan menonton video kelas yang disebut di jawaban, kontak kosong.
- Jangan pakai peran harga.
TXT;
}
