<!doctype html>
<html lang="id">
<body style="margin:0;padding:24px;background:#FAFAF9;color:#0A0A0A;font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:1.6">
  <div style="max-width:520px;margin:0 auto">
    <p style="margin:0 0 20px;font-weight:700;font-size:18px">Pitcar Academy</p>
    <p style="margin:0 0 12px">Halo {{ $first }},</p>
    @if ($step === '1d')
      <p style="margin:0 0 12px">Kamu sempat memesan <strong>{{ implode(' + ', $titles) }}</strong>, tapi pembayarannya belum selesai. Kalau masih berminat, pesananmu bisa dilanjutkan sekarang.</p>
    @else
      <p style="margin:0 0 12px">Kamu baru saja memesan <strong>{{ implode(' + ', $titles) }}</strong>, tapi pembayarannya belum selesai.</p>
    @endif
    @if ($hasVoucher)
      <div style="margin:16px 0;padding:14px 16px;background:#FFFFFF;border:1px solid #E7E5E4;border-left:4px solid #CC0000">
        <p style="margin:0 0 4px;font-size:14px;color:#57534E">{{ $voucherLabel }}</p>
        <p style="margin:0 0 4px">Kode voucher: <strong style="letter-spacing:1px">{{ $code }}</strong></p>
        <p style="margin:0">Potongan {{ $discount }} untuk pesanan ini, jadi total {{ $totalText }}.@if ($until) Kode berlaku sampai {{ $until }}.@endif</p>
      </div>
      <p style="margin:0 0 12px;font-size:14px;color:#57534E">Buka halaman pembayaran lewat tombol di bawah, lalu tekan "Pakai" pada voucher ini sebelum membayar.</p>
    @else
      <p style="margin:0 0 12px">Total pesananmu {{ $totalText }}. Setelah bayar, materinya langsung terbuka dan bisa ditonton dari HP atau laptop.</p>
    @endif
    <p style="margin:24px 0"><a href="{{ $url }}" style="display:inline-block;padding:14px 24px;background:#CC0000;color:#FFFFFF;text-decoration:none;font-weight:700;border-radius:2px">Lanjutkan pembayaran</a></p>
    <p style="margin:0 0 12px">Ada kendala saat membayar atau pertanyaan soal kelasnya? <a href="{{ $helpUrl }}" style="color:#CC0000">Tanya lewat WhatsApp</a>{{ $canReply ? ', atau balas email ini saja' : '' }}.</p>
    <p style="margin:0 0 12px;font-size:14px;color:#57534E">Kalau sudah tidak berminat, abaikan email ini.@if ($step === '1d') Ini pengingat terakhir untuk pesanan ini.@endif</p>
    <p style="margin:0;font-size:14px;color:#57534E">Kalau tombol tidak bisa ditekan, salin alamat ini ke browser:<br>{{ $url }}</p>
  </div>
</body>
</html>
