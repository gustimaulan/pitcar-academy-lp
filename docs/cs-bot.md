# Pitcar CS Bot

Bot yang membalas komentar dan DM sosial media semua cabang Pitcar lewat Tebar dan Claude.
Terpisah dari AI Pitcar Academy: kodenya di `backend/app/CsBot/`, tabelnya `csbot_*`,
kunci Anthropic-nya sendiri.

Rancangan: `docs/superpowers/specs/2026-12-18-pitcar-cs-bot-design.md`.

## Cara kerja singkat

1. `php artisan csbot:poll` jalan tiap 2 menit lewat penjadwal. Perintah ini mengambil komentar
   yang belum dibalas dan DM yang terbuka dari Tebar, hanya untuk workspace cabang yang aktif.
2. Tiap pesan baru masuk antrean dengan jeda acak (komentar 2 sampai 8 menit, DM 1 sampai 3 menit).
3. Bot memutuskan: balas, oper ke CS, abaikan, atau sembunyikan. Keputusan dan alasannya
   tercatat di menu **CS Bot Pitcar > Pesan masuk**.
4. Cabang mode **Draf**: tidak ada yang dikirim. Cabang mode **Live**: balasan dikirim lewat Tebar.

Butuh worker antrean (`php artisan queue:work`) dan penjadwal (`php artisan schedule:run` tiap menit),
yang sudah dipakai backend ini.

## Menyalakan

Isi di `.env` server, lalu `php artisan config:cache` dan `php artisan migrate`:

| Variabel | Isi |
|---|---|
| `CSBOT_ENABLED` | `true` untuk menyalakan. Bisa juga dari panel: CS Bot Pitcar > Pengaturan |
| `CSBOT_ANTHROPIC_API_KEY` | Kunci Anthropic khusus bot, dengan batas biaya bulanan di Console |
| `CSBOT_TEBAR_API_KEY` | Kunci Tebar `tb_live_…`, workspace "Semua workspace", centang "Izinkan menulis" |
| `CSBOT_TEBAR_MCP_URL` | Bawaan `https://api.tebar.app/mcp` |
| `CSBOT_MODEL_TRIAGE`, `CSBOT_MODEL_ANSWER`, `CSBOT_MODEL_TECHNICAL` | Kosong = Haiku, Haiku, Sonnet |

## Menambah cabang

Panel admin > CS Bot Pitcar > Cabang > Tambah cabang. Isi nama, ID workspace Tebar, dan Knowledge
(alamat, jam buka, layanan, promo dan masa berlakunya). Cabang baru selalu mulai mati dan di mode Draf.

Bot hanya menjawab dari Knowledge. Tautan, nomor telepon, dan harga yang tidak tertulis di
Knowledge ditahan sebelum terkirim, dan pesannya dioper ke CS.

## Dari Draf ke Live

1. Nyalakan cabang di mode Draf dan periksa draf bot di Pesan masuk selama 3 sampai 5 hari.
2. Matikan "Balas dengan AI" di automation Tebar cabang itu, supaya pelanggan tidak dibalas dua kali.
3. Ubah mode cabang ke Live.

## Yang belum ada

- **Belum diuji ke Tebar sungguhan.** Klien MCP (`app/CsBot/Tebar/McpTebarClient.php`) ditulis dari
  protokol MCP dan dari bentuk data yang dikembalikan tool Tebar, dan dites dengan server tiruan.
  Uji pertama dengan kunci Pitcar harus dilakukan di mode Draf.
- **Webhook Tebar.** Format payload dan `Tebar-Signature` belum terverifikasi; bot memakai polling.
- **Notifikasi operan ke WA CS cabang.** Butuh template WhatsApp yang disetujui Meta. Saat ini
  operan muncul di Pesan masuk dan di lonceng notifikasi admin.
- **TikTok dan komentar Facebook.** Tool Tebar yang dipakai hanya menyebut Instagram, Threads, dan Messenger.
- Laporan harian dan alert ke tim sysdev.

## Dikelola dari Sokasistem

CS membaca dan membalas pesan dari aplikasi CS Bot di Sokasistem. Mesin bot tetap di sini; Odoo (`pitcar_custom`, `models/csbot.py`) memanggil API di bawah dengan token server, jadi token tidak pernah sampai ke browser.

- Alamat: `/api/csbot/v1`, header `Authorization: Bearer <CSBOT_DESK_TOKEN>`. Tanpa `CSBOT_DESK_TOKEN` di `.env`, API mati (503).
- Setiap permintaan membawa `scope`: `*` untuk semua cabang, atau slug cabang dipisah koma. Tanpa `scope` tidak ada yang terlihat.
- `GET inbound` (tab `perlu|draf|dibalas|semua`, `kind`, `q`, `before`), `GET inbound/{id}`, `POST inbound/{id}/reply`, `POST inbound/{id}/resolve`.
- `GET branches`, `PATCH branches/{slug}` (mode, is_active), `GET/PATCH settings` (saklar utama).
- `PUT branches/{slug}/knowledge`: daftar promo dan pengetahuan berstatus Tayang dari Info Produk & Promo. Kiriman baru menggantikan yang lama seluruhnya. Promo dipakai hanya di dalam masa berlakunya (WIB). Teks Knowledge di panel tetap dipakai sebagai tambahan.

Balasan CS tidak diperiksa ReplyGuard (orangnya yang bertanggung jawab), tidak memakan jatah 30 balasan per jam milik bot, dan tercatat dengan nama pengirimnya. Balasan bot yang ditolak platform bisa ditutup CS tanpa membalas (`skipped`, alasan `ditutup_cs`).

Slug cabang di sini harus sama dengan yang dipakai Odoo: `purwokerto`, `purbalingga`, `tegal`, `batam`, `cilacap`, `accessories` (bawaan dari nama database), atau isi System Parameter `pitcar.csbot.branch` di database cabangnya.

### Knowledge, gaya bahasa, dan konteks (19 Des 2026)

- `PATCH /api/csbot/v1/branches/{slug}` juga menerima `knowledge` dan `cs_whatsapp`; `PATCH /settings` menerima `style` (kosong = kembali ke gaya bawaan). Keduanya diubah dari Pengaturan bot di Sokasistem.
- Untuk komentar, prompt memuat sampai delapan komentar lain di postingan yang sama beserta jawaban Pitcar (`<komentar_lain_di_postingan>`), diambil dari tabel sendiri tanpa panggilan baru ke Tebar.
- Triase mengisi `ditujukan_ke` (pitcar, orang_lain, konten) dan `nada` (serius, bercanda). Komplain yang bercanda dan tidak ditujukan ke Pitcar diperlakukan sebagai pesan ringan; komplain ke Pitcar tetap dioper ke CS.

## Draf dengan AI dari Sokasistem (19 Des 2026)

Dua endpoint desk memakai kunci bot untuk menulis draf. Tidak ada yang disimpan di sini; orangnya
memeriksa dulu di Sokasistem, lalu Sokasistem yang menyimpan.

- `POST /api/csbot/v1/branches/{slug}/knowledge/draft` (`scope`, `notes`, `current`): catatan mentah
  dan Knowledge di layar dirapikan menjadi satu teks Knowledge. Jawaban: `knowledge`, `note`.
- `POST /api/csbot/v1/drafts/items` (`text`, `kind` opsional, `today`, `branch`): teks flyer atau
  caption dipecah menjadi butir promo dan pengetahuan, paling banyak 40. Jawaban: `items`, `note`.
  Harga dan tanggal yang tidak tertulis dikembalikan kosong, bukan ditebak.

Keduanya dibatasi 20 panggilan per menit dan memakai model `CSBOT_MODEL_DRAFT`
(bawaan `claude-sonnet-5-5`). Kode: `app/CsBot/Desk/Drafter.php`.
