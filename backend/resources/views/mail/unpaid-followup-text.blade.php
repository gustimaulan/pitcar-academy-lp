Halo {{ $first }},

@if ($step === '1d')
Kamu sempat memesan {{ implode(' + ', $titles) }}, tapi pembayarannya belum selesai. Kalau masih berminat, pesananmu bisa dilanjutkan sekarang.
@else
Kamu baru saja memesan {{ implode(' + ', $titles) }}, tapi pembayarannya belum selesai.
@endif

@if ($hasVoucher)
{{ $voucherLabel }}
Kode voucher: {{ $code }}
Potongan {{ $discount }} untuk pesanan ini, jadi total {{ $totalText }}.@if ($until) Kode berlaku sampai {{ $until }}.@endif

Buka tautan di bawah, lalu tekan "Pakai" pada voucher ini sebelum membayar.
@else
Total pesananmu {{ $totalText }}. Setelah bayar, materinya langsung terbuka dan bisa ditonton dari HP atau laptop.
@endif

Lanjutkan pembayaran: {{ $url }}

Ada kendala saat membayar atau pertanyaan soal kelasnya? Tanya lewat WhatsApp: {{ $helpUrl }}

Kalau sudah tidak berminat, abaikan email ini.@if ($step === '1d') Ini pengingat terakhir untuk pesanan ini.@endif

Pitcar Academy
