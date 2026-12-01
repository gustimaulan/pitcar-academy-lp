# Template WhatsApp follow-up pesanan belum dibayar

Usulan untuk disetujui pemilik, lalu didaftarkan ke Meta lewat dashboard kirimdev. Belum ada yang dikirim ke Meta atau kirimdev.

Semua template: bahasa `id` (sama dengan `KIRIMDEV_TEMPLATE_LANGUAGE`), tanpa header, tanpa footer, tanpa tombol. Tautan dikirim sebagai variabel di badan pesan, karena pengirim kita (`KirimdevClient::sendTemplate`) hanya mengisi variabel badan. Kalau nanti ingin tombol "Lanjutkan pembayaran", klien perlu diperluas untuk komponen `button`.

Nama template di bawah adalah nilai bawaan. Nama yang disetujui bisa diganti di Pengaturan > Follow-up pesanan belum dibayar, tanpa deploy.

Catatan kategori: Meta menilai isi pesan, bukan label yang kita pilih. Pengingat untuk menyelesaikan pembelian sering dikategorikan ulang menjadi MARKETING walaupun diajukan sebagai UTILITY. Template 1 jam diajukan sebagai UTILITY karena isinya murni soal pesanan yang sudah dibuat pembeli. Kalau Meta mengubahnya, biarkan; hanya biaya per pesan yang berbeda. Dua template 1 hari diajukan sebagai MARKETING karena memuat ajakan atau voucher.

Persetujuan penerima: pembeli memberi nomor WhatsApp sendiri di form checkout. Pastikan form checkout menyebut bahwa nomor itu juga dipakai untuk info pesanan, karena pesan MARKETING butuh persetujuan penerima.

## 1. `academy_pesanan_1jam` (1 jam setelah pesanan)

- Kategori: UTILITY
- Bahasa: `id`
- Variabel badan:
  1. nama depan pembeli
  2. judul kelas (digabung dengan " + " kalau ada kelas tambahan)
  3. total pesanan, mis. `Rp99.000`
  4. tautan lanjutkan pembayaran

Badan:

```
Halo {{1}}, kamu tadi memesan {{2}} di Pitcar Academy, tapi pembayarannya belum selesai.

Total pesananmu {{3}}. Kamu bisa melanjutkan pembayaran di sini:
{{4}}

Ada kendala saat membayar? Balas pesan ini, kami bantu.
```

Contoh nilai untuk pengajuan:
1. `Budi`
2. `Kelas Dasar Pemeriksaan dan Perawatan AC Mobil`
3. `Rp99.000`
4. `https://academy.pitcar.co.id/checkout/?kelas=kelas-online-ac&utm_source=followup&utm_medium=whatsapp&utm_campaign=unpaid_1h`

## 2. `academy_pesanan_1hari` (1 hari setelah pesanan, tanpa voucher)

- Kategori: MARKETING
- Bahasa: `id`
- Variabel badan: sama dengan template 1 (1 nama, 2 judul kelas, 3 total, 4 tautan)

Badan:

```
Halo {{1}}, kamu sempat memesan {{2}} di Pitcar Academy, tapi belum sempat membayarnya.

Kalau masih berminat, pesananmu senilai {{3}} bisa dilanjutkan di sini:
{{4}}

Kalau sudah tidak berminat, abaikan saja pesan ini. Ada pertanyaan soal isi kelasnya? Balas pesan ini.
```

Contoh nilai:
1. `Budi`
2. `Kelas Inspeksi Mobil Bekas`
3. `Rp99.000`
4. `https://academy.pitcar.co.id/checkout/?kelas=kelas-online-inspeksi&utm_source=followup&utm_medium=whatsapp&utm_campaign=unpaid_1d`

## 3. `academy_pesanan_1hari_voucher` (1 hari setelah pesanan, dengan voucher)

- Kategori: MARKETING
- Bahasa: `id`
- Variabel badan:
  1. nama depan pembeli
  2. judul kelas
  3. kode voucher, mis. `BALIK25`
  4. nilai potongan untuk pesanan ini, mis. `Rp25.000`
  5. total setelah potongan, mis. `Rp74.000`
  6. masa berlaku, salah satu dari `sampai 12 Desember 2026, 17:00 WIB` atau `selama masih tersedia` (sistem hanya menulis tanggal kalau voucher punya tanggal berakhir; tidak pernah mengarang batas waktu)
  7. tautan lanjutkan pembayaran (vouchernya tampil di sana; pembeli menekan "Pakai" sendiri)

Badan:

```
Halo {{1}}, kamu sempat memesan {{2}} di Pitcar Academy, tapi belum sempat membayarnya.

Untuk pesanan ini ada voucher {{3}}, potongannya {{4}}, jadi totalnya {{5}}. Kodenya bisa dipakai {{6}}.

Lanjutkan pembayaran di sini, lalu tekan "Pakai" pada vouchernya:
{{7}}

Kalau sudah tidak berminat, abaikan saja pesan ini. Ada pertanyaan? Balas pesan ini.
```

Contoh nilai:
1. `Budi`
2. `Kelas Dasar Pemeriksaan dan Perawatan AC Mobil`
3. `BALIK25`
4. `Rp25.000`
5. `Rp74.000`
6. `sampai 12 Desember 2026, 17:00 WIB`
7. `https://academy.pitcar.co.id/checkout/?kelas=kelas-online-ac&voucher=BALIK25&utm_source=followup&utm_medium=whatsapp&utm_campaign=unpaid_1d`

## Aturan Meta yang sudah diperhatikan

- Variabel tidak boleh berada di awal atau akhir badan, dan tidak boleh berdampingan tanpa teks di antaranya. Semua usulan di atas memenuhinya.
- Nilai variabel tidak boleh berisi baris baru atau spasi beruntun; `KirimdevClient` sudah merapikannya.
- Tidak ada huruf kapital berteriak, tidak ada tanda pisah panjang, tidak ada janji batas waktu palsu.

## Setelah disetujui

1. Kalau nama final berbeda dari nama di atas, ubah di Pengaturan > Follow-up pesanan belum dibayar.
2. Pastikan `KIRIMDEV_API_KEY` dan `KIRIMDEV_PHONE_NUMBER_ID` terisi di server. Tanpa itu, kanal WhatsApp melewati pengiriman dan tidak mencatat apa pun (email tetap jalan).
3. Nyalakan satu per satu: mulai dari email 1 jam, lalu WhatsApp 1 jam, lalu langkah 1 hari. Pratinjau yang akan dikirim: `php artisan lms:send-unpaid-follow-ups --dry-run`.
