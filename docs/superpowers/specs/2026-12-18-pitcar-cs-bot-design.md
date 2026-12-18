# Pitcar CS Bot: rancangan penempatan di repo ini

Tanggal: 18 Desember 2026
Spesifikasi sumber: https://claude.ai/artifact/AggCx3fZXK8txniHrde6Kv ("Spesifikasi Pitcar CS Bot (Tebar + Claude)")

Dokumen ini tidak mengulang spesifikasi. Isinya hanya: bagaimana spesifikasi itu
ditempatkan di repo `pitcar-academy-lp`, dan di mana rancangan ini menyimpang darinya.

## Tujuan dan alasan

Satu bot yang membalas komentar dan DM sosial media semua cabang Pitcar lewat Tebar
dan Claude. Alasannya: Agent bawaan Tebar dibatasi 5 per paket dan terikat ke satu
workspace, sedangkan Pitcar punya 8 workspace dan akan bertambah.

Keputusan pemilik (18 Des 2026):

- Bot ini untuk Pitcar keseluruhan, bukan Pitcar Academy.
- Tidak digabung dengan AI Pitcar Academy.
- Tidak perlu repo terpisah; cukup filenya yang dipisah.

## Tujuan, bukan tujuan, dan yang harus dihindari

Tujuan build pertama (tahap 2 di spesifikasi, "prototipe mode draft"):

- Mengambil komentar dan DM yang belum dibalas dari Tebar secara berkala.
- Memutuskan per pesan: balas, oper ke CS, abaikan, atau sembunyikan.
- Menyimpan keputusan dan draf balasan untuk diperiksa admin.
- Mengirim balasan hanya untuk cabang yang modenya `live`. Semua cabang mulai `draft`.

Bukan tujuan build pertama:

- Webhook Tebar. Format payload dan algoritma `Tebar-Signature` belum terverifikasi;
  polling dulu, webhook ditambahkan setelah checklist tahap 1 terjawab.
- Komentar TikTok dan Facebook, balasan bergambar, analitik sentimen (di luar v1 menurut spesifikasi).
- Laporan harian dan alert WA ke tim sysdev (tahap 4).

Yang harus dihindari:

- Balasan publik yang salah harga atau promo. Saat ragu, bot diam dan mengoper.
- Balasan ganda (bot dan automation "Balas dengan AI" Tebar, atau dua kali polling).
- Perubahan perilaku pada AI Pitcar Academy (tutor siswa, asisten admin, WhatsApp AI).

## Pendekatan

1. **Repo dan service terpisah di Coolify** (seperti di spesifikasi). Paling terisolasi,
   tetapi butuh repo, deploy, database, dan panel admin baru. Ditolak pemilik: tidak perlu repo terpisah.
2. **Dicampur ke kode AI yang ada** (`app/Services/Ai`, `app/Services/WhatsAppAi`).
   Paling sedikit kode baru, tetapi melanggar "jangan digabung" dan setiap perubahan bot
   berisiko mengubah AI Academy.
3. **Modul sendiri di dalam backend Laravel yang ada.** Dipilih. Semua file bot ada di
   satu folder dengan tabel, konfigurasi, API key, dan menu admin sendiri; yang dipakai
   bersama hanya kerangka aplikasinya (antrian, penjadwal, panel admin, login admin).

Konsekuensi pilihan 3 yang berbeda dari spesifikasi:

- Bot jalan di backend Academy (VPS yang sama), bukan container sendiri di Coolify.
  Subdomain `csbot.pitcar.co.id` tidak diperlukan; alamat webhook nantinya ada di domain API Academy.
- Bot dan Academy berbagi database, antrian, dan jadwal deploy. Gangguan berat pada
  salah satunya bisa terasa di yang lain. Pemisahan hanya di tingkat file dan tabel.

## Penempatan file

| Bagian | Lokasi |
|---|---|
| Semua kode bot | `backend/app/CsBot/` (namespace `App\CsBot`): `Models/`, `Tebar/`, `Brain/`, `Jobs/`, `Console/`, `Filament/` |
| Konfigurasi | `backend/config/csbot.php` |
| Tabel | migrasi berawalan `csbot_`: `csbot_branches`, `csbot_inbound`, `csbot_replies`, `csbot_handoffs` |
| Tes | `backend/tests/Feature/CsBot/` |
| Menu admin | grup navigasi baru "CS Bot Pitcar" |

File Academy yang disentuh, dan hanya untuk mendaftarkan modul:

- `bootstrap/providers.php`: satu baris untuk `App\CsBot\CsBotServiceProvider`, yang mendaftarkan
  perintah polling dan jadwalnya (jadi `routes/console.php` tidak disentuh).
- Penyedia panel Filament: agar halaman di `app/CsBot/Filament` ditemukan, dan grup menu "CS Bot Pitcar".
- `.env.example`: variabel `CSBOT_*`.
- `phpunit.xml`: batas memori tes 512M. Suite lama sudah dekat batas 128M dan tes bot melewatinya.

Tidak ada perubahan pada `app/Services/Ai`, `app/Services/WhatsAppAi`, atau tabelnya.

## Rancangan

**Klien Claude sendiri.** `App\CsBot\Brain\Claude` memakai SDK `anthropic-ai/sdk` yang
sudah terpasang, dengan `CSBOT_ANTHROPIC_API_KEY` sendiri, sehingga biaya bot terpisah
dari Academy dan batas bulanan bisa dipasang di Console. Model: `claude-haiku-5-5` untuk
triase dan balasan ringan, `claude-sonnet-5-5` untuk pertanyaan teknis, keduanya bisa
diganti lewat `.env`. Keputusan diambil lewat pemanggilan tool wajib (bukan JSON yang
diurai dari teks), pola yang sama dengan WhatsApp AI; hasil yang tidak terpakai berarti oper ke CS.

**Klien Tebar.** `App\CsBot\Tebar\TebarClient` adalah antarmuka dengan satu implementasi:
panggilan tool MCP (`tools/call`) ke `https://api.tebar.app/mcp` dengan `Authorization: Bearer`.
Tool yang dipakai sesuai tabel di spesifikasi. Karena hanya ada satu antarmuka, pindah ke
REST nanti tidak mengubah bagian lain. Tes memakai klien palsu.

**Alur satu pesan.**

1. Perintah `csbot:poll` (tiap 2 menit) mengambil komentar `unreplied` dan DM `open`
   tiap cabang aktif, menyimpannya ke `csbot_inbound` (`tebar_id` unik, jadi aman diulang).
2. Tiap baris baru mengantre job dengan jeda acak: komentar 2 sampai 8 menit, DM 1 sampai 3 menit.
3. Job memeriksa aturan tanpa model lebih dulu: cabang nonaktif, komentar dari akun Pitcar
   sendiri, thread sudah dibalas admin, jendela DM 24 jam tertutup, batas 30 balasan per akun per jam.
4. Triase (Haiku) memberi kategori. `harga_booking` dan `komplain` langsung dioper dengan
   balasan template; `spam` diabaikan atau disembunyikan; `ringan`/`info` dijawab Haiku; `teknis` dijawab Sonnet.
5. Balasan hanya dipakai jika `aksi = balas` dan `yakin >= 0.7`, lalu melewati pemeriksa
   akhir: batas panjang (komentar 2.200, DM 1.000 karakter), tanpa tautan yang tidak ada di Knowledge cabang.
6. Mode `draft`: balasan disimpan di `csbot_replies`, tidak dikirim. Mode `live`: dikirim
   lewat Tebar, lalu `set_comment_status(replied)` atau `set_conversation_status(done)`.

**Prompt.** Tiga bagian seperti di spesifikasi: gaya "Mincar" (sama untuk semua cabang),
Knowledge cabang, konteks pesan. Dua bagian pertama di-cache.

**Admin.** Halaman cabang (aktif, mode `draft`/`live`, Knowledge, WA CS), daftar pesan
masuk dengan keputusan dan draf bot, dan daftar operan.

## Keputusan yang saya ambil (bisa dikoreksi)

- **Cabang dan Knowledge disimpan di database dan diedit di panel admin**, bukan di
  `config/branches.yaml` dan `knowledge/<cabang>.md`. Alasan: tim marketing yang mengisi
  Knowledge tidak mengedit file di repo, dan perubahan berlaku tanpa deploy. Menambah cabang
  tetap tanpa ubah kode.
- **`settings` digabung ke `csbot_branches`** (kolom aktif dan mode), karena isinya per cabang.
- **Operan di build pertama tercatat di panel admin dan lonceng notifikasi, belum ke WhatsApp.**
  Lihat pertanyaan terbuka nomor 2.
- **Gaya "Mincar" awal saya tulis dari ringkasan di spesifikasi** (sapaan "kak"/"om", 1 sampai 3
  kalimat, emoji secukupnya, tidak mengarang harga atau promo), bisa diedit di panel. Teks asli
  2.287 karakter dari agent "CS Sosial Media" belum saya lihat.

## Pertanyaan terbuka

1. **Akses Tebar Pitcar.** Konektor Tebar di sesi kerja ini terhubung ke akun lain
   (`@benahfinansial`, `@gascpns.id`). Checklist tahap 1 di spesifikasi dan uji coba nyata
   butuh key `tb_live_…` Pitcar di `.env`.
2. **Notifikasi operan ke WA CS.** WhatsApp hanya mengizinkan teks bebas dalam 24 jam setelah
   penerima mengirim pesan. Nomor CS cabang hampir pasti di luar jendela itu, jadi notifikasi
   butuh template yang disetujui Meta. Template itu belum ada.
3. **Cabang tanpa akun yang bisa dibalas.** Utama dan Tegal hanya punya TikTok; tool komentar
   dan DM Tebar hanya menyebut Instagram, Threads, dan Messenger.

## Yang diserahkan ke pembangun

Nama kelas di dalam `App\CsBot`, bentuk persis kolom tabel, dan susunan halaman admin,
selama mengikuti pola yang sudah ada di `app/Services/WhatsAppAi` dan halaman Filament lain.
