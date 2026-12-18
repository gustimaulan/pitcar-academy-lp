# Knowledge awal tiap cabang untuk CS Bot

Teksnya ada di `backend/resources/csbot/knowledge/<slug>.txt`, satu file per cabang
(`utama`, `purwokerto`, `purbalingga`, `batam`, `tegal`, `cilacap`, `accessories`, `yogyakarta`).

Mengisikannya ke panel, di server:

    php artisan csbot:knowledge

Perintah itu hanya mengisi Knowledge dan nomor WA CS yang **masih kosong**; yang sudah diisi tim tidak
disentuh. Cabang dicocokkan lewat slug atau External ID workspace Tebar-nya. Setelah terisi, teks di
panel itulah yang berlaku dan diedit tim; file di repo hanya titik awal.

Sumber: data situs pitcar.co.id di repo `pitcar-astro` (`src/data/jaringan.ts`, `layanan.ts`, `faq.ts`),
yang menurut catatannya dikonfirmasi pemilik pada 17 November 2026. Tidak ada yang dikarang.

## Dari mana isinya

- **Jam buka** (setiap hari 08.00 sampai 17.00, semua cabang): dari pemilik, 19 Desember 2026.
- **Alamat Purwokerto, nomor WA, tautan Maps, layanan Purwokerto:** dari data situs.
- **Alamat Tegal dan Cilacap:** dari pencarian web, bukan dari data Pitcar. Tegal konsisten di beberapa
  sumber (Radar Tegal, TikTok cabang). Cilacap punya satu listing lama dengan alamat lain
  (Jl. Laks. L. RE Martadinata 83). **Tolong cek keduanya sebelum cabangnya dinaikkan ke Live.**

## Yang masih kosong

Bot tidak menjawab hal-hal ini sampai ditambahkan; pelanggan diarahkan ke admin cabang.

- **Alamat Purbalingga, Batam, Yogyakarta, dan Accessories.** Tidak ketemu di pencarian web.
  Yang ada hanya tautan Google Maps (kecuali Yogyakarta, yang tidak punya).
- **Promo.** Diperbarui tiap bulan, jadi tim menambahkannya sendiri di Knowledge, dengan tanggal
  berakhirnya, misalnya `Promo Desember: ... (berlaku sampai 31 Desember 2026)`. Promo yang sudah
  lewat harus dihapus, karena bot akan terus menyebutnya selama masih tertulis.
- **Daftar layanan cabang selain Purwokerto.** Daftar layanan di situs ditulis untuk Purwokerto.
- **Nomor WA Yogyakarta.** Sementara memakai nomor pusat.
- **Daftar produk Accessories.**
