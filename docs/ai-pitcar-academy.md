# AI Pitcar Academy: asisten tim, tutor kelas, dan motion

Dua asisten memakai mesin yang sama:

- **Asisten AI di dashboard** (`/admin`, menu AI): membaca data penjualan, iklan, pengunjung, lead, kelas, dan siswa, lalu menjawab tim. Ia juga bisa membuat motion promosi kelas.
- **AI Pitcar Academy di halaman kelas**: menjawab pertanyaan siswa tentang materi kelas yang sedang dibuka, membaca daftar video dan lampiran PDF kelas itu. Jawabannya bisa diubah menjadi motion penjelasan langkah demi langkah.

## Pengaturan (admin)

Menu **Pengaturan > AI Pitcar Academy**, hanya untuk Admin.

1. **Claude** aktif bila `ANTHROPIC_API_KEY` terisi di `.env` server.
2. **GPT** aktif setelah kunci OpenAI dan nama model diisi di halaman ini. Kunci diperiksa ke OpenAI sebelum disimpan dan disimpan terenkripsi. Kosongkan kolom kunci untuk memakai kunci yang sudah tersimpan.
3. **Siapa yang menjawab**: pilih Claude atau GPT untuk siswa dan untuk tim. Bila yang dipilih belum aktif, AI memakai yang aktif.
4. **Poster (model gambar OpenAI)**: isi nama model gambar persis seperti di akun OpenAI, pilih kualitas (rendah, sedang, tinggi; makin tinggi makin mahal), dan batas poster per orang per hari (bawaan 20, 0 = tanpa batas). Poster memakai kunci OpenAI yang sama dan aktif apa pun AI yang menjawab. Model diperiksa ke OpenAI sebelum disimpan.
5. **Motion siswa per hari**: jatah motion tiap siswa per hari (bawaan 5). Isi 0 untuk mematikan tombol motion di halaman kelas.

## Bertanya data (tim)

1. Bila Claude dan GPT sama-sama aktif, pilih salah satu di atas kotak pertanyaan.
2. Tulis pertanyaan dengan rentang waktunya, misalnya "penjualan 7 hari terakhir dibanding minggu sebelumnya".
3. Tekan **Tanya**. Jawaban muncul sendiri dalam 10 sampai 40 detik; di bawahnya tertulis siapa yang menjawab.
4. Pakai **Chat baru** untuk topik lain.

## Membuat poster promosi (tim)

1. Minta dengan bahasa biasa: kelas, ukuran (persegi untuk feed 1:1, potret untuk feed atau story 2:3, lanskap untuk banner), dan suasana foto. Contoh: "Buat poster feed promosi kelas online AC dengan harga dari data, foto mekanik memeriksa AC mobil."
2. AI mengambil nama kelas dan harga dari data, menulis teks pendek di gambar, lalu menulis caption di bawah judul **Caption**.
3. Poster dibuat di belakang dan muncul sekitar satu menit kemudian. Halaman memperbarui sendiri.
4. Wordmark PITCAR ACADEMY ditempel di pojok kiri bawah oleh halaman, bukan digambar model, jadi ejaannya selalu benar.
5. Periksa ejaan teks dan harga di poster. Model gambar kadang salah eja: tekan **Buat ulang** atau minta poster baru.
6. Tekan **Unduh PNG**. Bila gagal, pesan kesalahannya tampil dengan tombol **Buat ulang**.

## Membuat motion promosi (tim)

1. Minta dengan bahasa biasa, sebutkan kelas, format (Reels atau Story 9:16, feed 4:5, persegi 1:1), latar (malam, kertas, merah), dan ajakan. Contoh: "Buat motion Reels promosi kelas online AC dengan harga dari data, ajakan Daftar sekarang."
2. Sebutkan situs atau nomor WhatsApp bila ingin tampil di kartu penutup. AI tidak mengarang kontak, harga, atau angka.
3. Motion tampil di jawaban dan berputar sendiri. Periksa teks dan harga dengan **Jeda** dan **Dari awal**.
4. Tekan **Unduh MP4**, tunggu persentasenya selesai, lalu unggah ke Instagram atau TikTok bersama caption dari jawaban. Untuk gambar diam, tekan **Jeda** di adegan yang diinginkan lalu **Unduh PNG**.
5. Minta perubahan dengan kalimat biasa, misalnya "adegan kedua lebih singkat" atau "ganti latar kertas".

## Motion penjelasan (siswa)

1. Siswa bertanya di tab AI halaman kelas.
2. Di bawah jawaban ada tombol **Lihat sebagai motion**. AI menyusun langkah dari jawaban itu menjadi animasi singkat.
3. Motion yang sudah dibuat tersimpan di riwayat chat dan tidak memotong jatah lagi bila dibuka ulang.
4. Siswa bisa memutar, menjeda, dan mengunduh gambar PNG atau video MP4.

## Catatan teknis

- Motion bukan video dari model AI. AI hanya menulis rencana adegan (`buat_motion`); browser menggambarnya di kanvas dan membuat MP4 di perangkat pengguna. Tidak ada biaya render di server.
- Rencana adegan dibersihkan di `MotionPlan::clean` (durasi, jumlah adegan, panjang teks) sebelum disimpan di `ai_messages.motion`.
- Pemutar ada di `src/scripts/motion/`. Halaman kelas memakainya langsung; dashboard memakai bundel di `backend/public/js/motion/`. Setelah mengubah pemutar, jalankan `npm run build:motion` dan commit hasilnya, karena deploy backend tidak menjalankan build JS.
- Tampilan motion mengikuti bagian "AI motion" di `DESIGN.md`.
- Poster disimpan di disk privat (`ai-images/{id}.png`) dan dibuka lewat `/ai-images/{id}`, hanya untuk yang meminta dan Admin. Pekerjaan poster yang terputus lebih dari 6 menit ditandai gagal.
- GPT memakai OpenAI Responses API dengan `store: false`. PDF kelas diunggah sekali ke OpenAI Files dan id-nya disimpan di `lesson_attachments.openai_file_id`.
