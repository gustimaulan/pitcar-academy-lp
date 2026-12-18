# Knowledge awal tiap cabang untuk CS Bot

Draf untuk disalin ke panel: **CS Bot Pitcar > Cabang > (cabang) > Knowledge**.
Salin hanya isi blok kode. Kolom "Nomor WA CS cabang" diisi dengan nomor yang tertulis di atas tiap blok.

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

---

## Utama

Nomor WA CS: `6285866224051`

```
Ini akun pusat Pitcar Service, jaringan bengkel mobil. Bukan akun satu cabang.

Cabang bengkel Pitcar: Purwokerto, Cilacap (Otokits by Pitcar), Purbalingga, Tegal, dan Batam.
Toko: Pitcar Auto Accessories dan Pitcar Autopart.
Bengkel pusat: Jl. Pancurawis No. 14, Purwokerto Selatan.
Jam buka semua cabang: setiap hari, 08.00 sampai 17.00 WIB. Jalur darurat tetap 24 jam.

WhatsApp admin pusat: 0858-6622-4051 (https://wa.me/6285866224051). Nomor ini juga jalur darurat 24 jam.
Untuk alamat cabang terdekat, pelanggan diarahkan chat ke admin lewat nomor itu.

Cara booking: lewat WhatsApp admin. Pelanggan mengirim tipe mobil, tahun, kilometer, dan keluhannya. Admin mencarikan jadwal dan cara pengerjaan yang cocok.

Tiga cara servis:
- Home Service: mekanik datang ke rumah atau kantor pelanggan.
- Pick Up Service: mobil dijemput, dikerjakan di workshop, lalu diantar kembali.
- Datang langsung ke workshop.

Darurat: layanan darurat 24 jam termasuk towing. Pelanggan mengirim lokasinya ke admin.

Biaya: tergantung kondisi mobil dan pekerjaannya. Admin memberi estimasi setelah konsultasi, dan kerusakan beserta estimasi biayanya dijelaskan sebelum pengerjaan dimulai. Jangan menyebut angka.

Pembayaran: setelah pekerjaan selesai admin mengirim nota. Bisa tunai atau transfer.

Free General Check Up: pemeriksaan umum kondisi mobil tanpa biaya, untuk 5 mobil setiap hari. Slotnya dibooking lewat admin.

Mobil Eropa dan Amerika ditangani: BMW, Mercedes-Benz, Volkswagen, Audi, MINI, Porsche, Renault, Peugeot, Ford, Chevrolet, Jeep.
```

## Pitcar Purwokerto

Nomor WA CS: `6285647679267`

```
Pitcar Service Purwokerto, bengkel mobil. Ini bengkel pusat Pitcar.

Alamat: Jl. Pancurawis No. 14, Purwokerto Selatan.
Jam buka: setiap hari, 08.00 sampai 17.00 WIB.
Google Maps: https://maps.google.com/?cid=6077907684789831576
WhatsApp admin cabang: 0856-4767-9267 (https://wa.me/6285647679267)
Darurat 24 jam: 0858-6622-4051 (https://wa.me/6285866224051)

Cara booking: lewat WhatsApp admin. Pelanggan mengirim tipe mobil, tahun, kilometer, dan keluhannya. Admin mencarikan jadwal dan cara pengerjaan yang cocok.

Tiga cara servis:
- Home Service: mekanik datang ke rumah atau kantor pelanggan.
- Pick Up Service: mobil dijemput, dikerjakan di workshop, lalu diantar kembali.
- Datang langsung ke workshop.

Layanan:
- Mesin: tune up bensin dan diesel, purging dan carbon clean, turun mesin (overhaul), servis radiator.
- Oli dan cairan: ganti oli mesin dan transmisi, kuras minyak rem, ganti air radiator (coolant). Merek: Shell, Mobil 1, Fastron, Castrol, TMO, Honda Genuine, dan lainnya.
- Kelistrikan dan diagnostik: scanning dan ECU reset, perbaikan dinamo ampere dan starter, perbaikan dan penggantian aki, servis sensor elektrikal.
- Rem dan kaki-kaki: servis rem dan bubut disc brake, ganti kampas rem, rekondisi shockbreaker, servis rack steer dan understeel.
- AC: flushing sistem AC, isi freon dan oli kompresor, perbaikan evaporator dan kebocoran, turun dashboard.
- Transmisi manual dan matic (AT, CVT, DCT, DSG): overhaul, ganti kampas kopling, kuras oli transmisi.
- Bodi dan detailing: body repair penyok dan keropos, cat per panel atau full body, poles, detailing interior, eksterior, dan mesin.
- Perawatan berkala: Paket Servis 10 Ribu KM, Paket Servis 40 Ribu KM, ganti filter udara dan filter AC, check-up 32 titik kendaraan.
- Mobil Eropa dan Amerika: BMW, Mercedes-Benz, Volkswagen, Audi, MINI, Porsche, Renault, Peugeot, Ford, Chevrolet, Jeep.
- Darurat dan home service: emergency call 24 jam, towing dan derek, mekanik panggilan, inspeksi mobil bekas di lokasi.

Biaya: tergantung kondisi mobil dan pekerjaannya. Admin memberi estimasi setelah konsultasi, dan kerusakan beserta estimasi biayanya dijelaskan sebelum pengerjaan dimulai. Jangan menyebut angka.

Pembayaran: setelah pekerjaan selesai admin mengirim nota. Bisa tunai atau transfer.

Free General Check Up: pemeriksaan umum kondisi mobil tanpa biaya, untuk 5 mobil setiap hari. Slotnya dibooking lewat admin.
```

## Pitcar Purbalingga

Nomor WA CS: `6285859056857`

```
Pitcar Purbalingga, bengkel mobil cabang Pitcar Service.

Jam buka: setiap hari, 08.00 sampai 17.00 WIB.
Google Maps: https://maps.google.com/?cid=5475464411957529969
WhatsApp admin cabang: 0858-5905-6857 (https://wa.me/6285859056857)

Cara booking: lewat WhatsApp admin cabang. Pelanggan mengirim tipe mobil, tahun, kilometer, dan keluhannya. Admin mencarikan jadwal dan cara pengerjaan yang cocok.

Alamat lengkap dan layanan yang tersedia di cabang ini: arahkan pelanggan ke admin cabang lewat WhatsApp di atas, atau ke tautan Google Maps.

Biaya: tergantung kondisi mobil dan pekerjaannya. Admin memberi estimasi setelah konsultasi. Jangan menyebut angka.
```

## Pitcar Batam

Nomor WA CS: `6282372437408`

```
Pitcar Batam, bengkel mobil cabang Pitcar Service.

Jam buka: setiap hari, 08.00 sampai 17.00 WIB.
Google Maps: https://maps.google.com/?cid=16569928097095192567
WhatsApp admin cabang: 0823-7243-7408 (https://wa.me/6282372437408)

Cara booking: lewat WhatsApp admin cabang. Pelanggan mengirim tipe mobil, tahun, kilometer, dan keluhannya. Admin mencarikan jadwal dan cara pengerjaan yang cocok.

Alamat lengkap dan layanan yang tersedia di cabang ini: arahkan pelanggan ke admin cabang lewat WhatsApp di atas, atau ke tautan Google Maps.

Biaya: tergantung kondisi mobil dan pekerjaannya. Admin memberi estimasi setelah konsultasi. Jangan menyebut angka.
```

## Pitcar Tegal

Nomor WA CS: `6285738340334`

```
Pitcar Tegal, bengkel mobil cabang Pitcar Service.

Alamat: Jl. Dr. Cipto Mangunkusumo No. 179, Sumurpanggang, Kec. Margadana, Kota Tegal.
Jam buka: setiap hari, 08.00 sampai 17.00 WIB.
Google Maps: https://maps.google.com/?cid=11462803128633279898
WhatsApp admin cabang: 0857-3834-0334 (https://wa.me/6285738340334)

Cara booking: lewat WhatsApp admin cabang. Pelanggan mengirim tipe mobil, tahun, kilometer, dan keluhannya. Admin mencarikan jadwal dan cara pengerjaan yang cocok.

Layanan yang tersedia di cabang ini: arahkan pelanggan ke admin cabang lewat WhatsApp di atas.

Biaya: tergantung kondisi mobil dan pekerjaannya. Admin memberi estimasi setelah konsultasi. Jangan menyebut angka.
```

## Pitcar Cilacap (Otokits)

Nomor WA CS: `6282180888106`

```
Otokits by Pitcar Cilacap, bengkel mobil. Cabang ini memakai nama Otokits dan bagian dari jaringan Pitcar Service.

Alamat: Jl. Pemintalan No. 63, Tambakreja, Cilacap Selatan.
Jam buka: setiap hari, 08.00 sampai 17.00 WIB.
Google Maps: https://maps.google.com/?cid=16994033649883454027
WhatsApp admin cabang: 0821-8088-8106 (https://wa.me/6282180888106)

Cara booking: lewat WhatsApp admin cabang. Pelanggan mengirim tipe mobil, tahun, kilometer, dan keluhannya. Admin mencarikan jadwal dan cara pengerjaan yang cocok.

Layanan yang tersedia di cabang ini: arahkan pelanggan ke admin cabang lewat WhatsApp di atas.

Biaya: tergantung kondisi mobil dan pekerjaannya. Admin memberi estimasi setelah konsultasi. Jangan menyebut angka.
```

## Pitcar Accessories

Nomor WA CS: `6288971343478`

```
Pitcar Auto Accessories, toko aksesori mobil. Ini toko, bukan bengkel servis.

Jam buka: setiap hari, 08.00 sampai 17.00 WIB.
Google Maps: https://maps.google.com/?cid=11771307101146667804
WhatsApp admin toko: 0889-7134-3478 (https://wa.me/6288971343478)

Cara tanya produk: lewat WhatsApp admin toko. Pelanggan mengirim tipe mobil, tahun, dan barang yang dicari.

Ketersediaan barang, harga, dan alamat lengkap: arahkan pelanggan ke admin toko lewat WhatsApp di atas. Jangan menyebut harga atau stok.

Untuk servis mobil, pelanggan diarahkan ke bengkel Pitcar Service.
```

## Pitcar Yogyakarta

Nomor WA CS: belum ada di data. Sementara memakai nomor pusat `6285866224051`.

```
Pitcar Service Yogyakarta, bengkel mobil cabang Pitcar Service.

Jam buka: setiap hari, 08.00 sampai 17.00 WIB.
WhatsApp admin (pusat): 0858-6622-4051 (https://wa.me/6285866224051)

Cara booking: lewat WhatsApp admin. Pelanggan mengirim tipe mobil, tahun, kilometer, dan keluhannya, dan menyebut cabang Yogyakarta.

Alamat lengkap dan layanan yang tersedia di cabang ini: arahkan pelanggan ke admin lewat WhatsApp di atas.

Biaya: tergantung kondisi mobil dan pekerjaannya. Admin memberi estimasi setelah konsultasi. Jangan menyebut angka.
```
