<?php

namespace App\Mail;

use App\Models\Order;
use App\Models\Voucher;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** A reminder to someone who ordered a class and has not paid: step 1h or 1d, with an optional voucher. */
class UnpaidOrderFollowUpMail extends Mailable
{
    /**
     * @param  array{voucher: Voucher, discount: int, total: int}|null  $offer  the voucher offered in the message
     */
    public function __construct(
        public Order $order,
        public string $step,
        public string $url,
        public int $total,
        public ?array $offer = null,
    ) {}

    public function envelope(): Envelope
    {
        $title = $this->order->purchaseTitle();
        $replyTo = config('mail.reply_to');

        return new Envelope(
            subject: match (true) {
                $this->step === '1d' && $this->offer !== null => 'Voucher untuk pesanan '.$title,
                $this->step === '1d' => 'Masih berminat dengan '.$title.'?',
                default => 'Pesanan '.$title.' kamu belum selesai dibayar',
            },
            replyTo: $replyTo ? [new Address($replyTo)] : [],
        );
    }

    public function content(): Content
    {
        $voucher = $this->offer['voucher'] ?? null;
        $data = [
            'first' => strtok(trim($this->order->student->name), ' ') ?: $this->order->student->name,
            'titles' => $this->order->purchasedCourses()->pluck('title')->all(),
            'step' => $this->step,
            'url' => $this->url,
            // Not "total": a public property of that name would overwrite it in the view.
            'totalText' => self::rupiah($this->total),
            'hasVoucher' => $this->offer !== null,
            'code' => $voucher?->code,
            'voucherLabel' => $voucher?->label,
            'discount' => $this->offer ? self::rupiah($this->offer['discount']) : null,
            // Only a real end date is ever stated.
            'until' => $voucher?->ends_at ? $voucher->ends_at->timezone(config('app.display_timezone'))->locale('id')->translatedFormat('j F Y, H:i').' WIB' : null,
            'canReply' => filled(config('mail.reply_to')),
            'helpUrl' => 'https://wa.me/'.config('followup.help_whatsapp').'?text='.rawurlencode('Halo Pitcar Academy, saya butuh bantuan soal pesanan '.$this->order->number.'.'),
        ];

        return new Content(view: 'mail.unpaid-followup', text: 'mail.unpaid-followup-text', with: $data);
    }

    public static function rupiah(int $amount): string
    {
        return 'Rp'.number_format($amount, 0, ',', '.');
    }
}
