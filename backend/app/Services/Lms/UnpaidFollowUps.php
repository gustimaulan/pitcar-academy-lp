<?php

namespace App\Services\Lms;

use App\Enums\OrderStatus;
use App\Jobs\SendBulkFollowUps;
use App\Mail\UnpaidOrderFollowUpMail;
use App\Models\Order;
use App\Models\OrderFollowUp;
use App\Models\Voucher;
use App\Services\Kirimdev\KirimdevClient;
use App\Support\WhatsAppNumber;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Messages buyers who ordered a class and never paid: step 1h an hour after
 * the order, step 1d a day after, each by email and WhatsApp, optionally with
 * a voucher. Everything is off until the admin switches a step and channel on.
 *
 * One row per order, step and channel (unique) is what stops a double send.
 * The order is checked again right before every message, so a buyer who paid
 * or got the class in the meantime is never nudged.
 */
class UnpaidFollowUps
{
    public function __construct(
        private KirimdevClient $kirimdev,
        private VoucherService $vouchers,
        private OrderReconciler $reconciler,
    ) {}

    /** Sends what is due and retries what failed softly. Returns how many messages were attempted. */
    public function run(): int
    {
        $tried = $this->retryPending();

        if (FollowUpSettings::liveSince() === null || ! FollowUpSettings::anyEnabled()) {
            return $tried;
        }

        foreach ($this->due() as ['order' => $order, 'step' => $step, 'channels' => $channels]) {
            $order = $this->recheck($order);

            if ($order === null || $this->dueStep($order) !== $step) {
                continue;
            }

            foreach ($channels as $channel) {
                $tried += (int) $this->deliver($order, $step, $channel);
            }
        }

        return $tried;
    }

    /**
     * Orders that need a message now, with the channels still open for it.
     * The newest unpaid order per buyer and class only, inside the window,
     * and never an order from before the feature went live.
     *
     * @return Collection<int, array{order: Order, step: string, channels: list<string>}>
     */
    public function due(): Collection
    {
        $since = FollowUpSettings::liveSince();

        if ($since === null) {
            return collect();
        }

        $oldest = max($since, now()->subHours((int) config('followup.max_age_hours')));

        $orders = Order::unpaid()
            ->with(['student', 'course', 'items.course'])
            ->where('created_at', '>=', $oldest)
            ->where('created_at', '<=', now()->subMinutes((int) config('followup.due_minutes.1h')))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')
                ->from('orders as newer')
                ->whereColumn('newer.student_id', 'orders.student_id')
                ->whereColumn('newer.course_id', 'orders.course_id')
                ->whereColumn('newer.id', '>', 'orders.id'))
            ->orderBy('id')
            ->limit(200)
            ->get();

        $done = OrderFollowUp::whereIn('order_id', $orders->modelKeys())->get()->groupBy('order_id');

        return $orders->map(function (Order $order) use ($done) {
            $step = $this->dueStep($order);

            if ($step === null) {
                return null;
            }

            $taken = ($done[$order->id] ?? collect())->where('step', $step)->pluck('channel')->all();
            $channels = array_values(array_diff(FollowUpSettings::channels($step), $taken));

            return $channels === [] ? null : ['order' => $order, 'step' => $step, 'channels' => $channels];
        })->filter()->values();
    }

    /**
     * Queues one message per selected order and channel, started by the team
     * from the order list, and hands them to the queue worker. Paid orders,
     * orders with a newer one for the same class, bad addresses, and buyers
     * messaged on that channel in the last day are left out and counted.
     *
     * @param  iterable<Order>  $orders
     * @param  list<string>  $channels
     * @return array{step: string, queued: array<string, int>, skipped: array<string, int>}
     */
    public function queueBulk(iterable $orders, array $channels, ?Voucher $voucher, ?int $userId): array
    {
        $step = OrderFollowUp::BULK_PREFIX.now()->format('ymdHis');
        $channels = array_values(array_intersect(OrderFollowUp::CHANNELS, $channels));
        $queued = array_fill_keys($channels, 0);
        $skipped = [];
        $skip = function (string $reason) use (&$skipped) {
            $skipped[$reason] = ($skipped[$reason] ?? 0) + 1;
        };

        foreach ($orders as $order) {
            $fresh = Order::unpaid()->with('student')->find($order->getKey());

            if ($fresh === null) {
                $skip('sudah dibayar atau sudah punya akses');

                continue;
            }

            $superseded = Order::where('student_id', $fresh->student_id)
                ->where('course_id', $fresh->course_id)
                ->where('id', '>', $fresh->id)
                ->exists();

            if ($superseded) {
                $skip('ada pesanan lebih baru untuk kelas yang sama');

                continue;
            }

            $any = false;

            foreach ($channels as $channel) {
                $reason = match (true) {
                    $channel === 'whatsapp' && ! $this->kirimdev->configured() => 'WhatsApp (kirimdev) belum diatur',
                    $channel === 'email' && ! filter_var($fresh->student->email, FILTER_VALIDATE_EMAIL) => 'email tidak valid',
                    $channel === 'whatsapp' && WhatsAppNumber::normalize($fresh->student->whatsapp) === null => 'nomor WhatsApp tidak valid',
                    $this->messagedRecently($fresh, $channel) => 'sudah dikirimi dalam '.(int) config('followup.bulk_cooldown_hours').' jam terakhir',
                    default => null,
                };

                if ($reason !== null) {
                    $skip(($channel === 'email' ? 'Email' : 'WA').': '.$reason);

                    continue;
                }

                OrderFollowUp::create([
                    'order_id' => $fresh->id,
                    'step' => $step,
                    'channel' => $channel,
                    'status' => 'queued',
                    'voucher_id' => $voucher?->id,
                ]);
                $queued[$channel]++;
                $any = true;
            }

            if ($any) {
                $fresh->update(['followed_up_at' => now(), 'followed_up_by' => $userId]);
            }
        }

        if (array_sum($queued) > 0) {
            SendBulkFollowUps::dispatch($step);
        }

        return ['step' => $step, 'queued' => $queued, 'skipped' => $skipped];
    }

    /** Sends every message still waiting in one bulk batch. Returns how many were attempted. */
    public function sendBatch(string $step): int
    {
        $tried = 0;

        OrderFollowUp::where('step', $step)->where('status', 'queued')->orderBy('id')->get()
            ->each(function (OrderFollowUp $row) use (&$tried) {
                $tried += (int) $this->sendQueued($row);
            });

        return $tried;
    }

    /** Anything queued, sending or sent to this order on this channel within the cooldown. */
    private function messagedRecently(Order $order, string $channel): bool
    {
        return OrderFollowUp::where('order_id', $order->id)
            ->where('channel', $channel)
            ->whereIn('status', ['queued', 'sending', 'sent'])
            ->where('created_at', '>=', now()->subHours((int) config('followup.bulk_cooldown_hours')))
            ->exists();
    }

    /** 1d once a day has passed, 1h before that; never 1h once 1d is due. Null outside the window. */
    public function dueStep(Order $order): ?string
    {
        $minutes = (now()->getTimestamp() - $order->created_at->getTimestamp()) / 60;

        return match (true) {
            $minutes > (int) config('followup.max_age_hours') * 60 => null,
            $minutes >= (int) config('followup.due_minutes.1d') => OrderFollowUp::STEP_1D,
            $minutes >= (int) config('followup.due_minutes.1h') => OrderFollowUp::STEP_1H,
            default => null,
        };
    }

    /** The link a buyer lands on: the same class's checkout, voucher filled in, tagged so sales can be attributed. */
    public static function resumeUrl(Order $order, string $step, string $channel, ?Voucher $voucher = null): string
    {
        $query = array_filter([
            'kelas' => $order->course->slug,
            'voucher' => $voucher?->code,
            'utm_source' => 'followup',
            'utm_medium' => $channel,
            'utm_campaign' => 'unpaid_'.$step,
        ]);

        return rtrim((string) config('lms.frontend_url'), '/').'/checkout/?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /** Fresh copy of the order if it still needs a message; null if it was paid, opened, or superseded. */
    private function recheck(Order $order): ?Order
    {
        if ($order->status === OrderStatus::Pending) {
            // A payment whose notification got lost shows up here.
            $order = $this->reconciler->refresh($order);
        }

        $fresh = Order::unpaid()->with(['student', 'course', 'items.course'])->find($order->id);

        if ($fresh === null) {
            return null;
        }

        $superseded = Order::where('student_id', $fresh->student_id)
            ->where('course_id', $fresh->course_id)
            ->where('id', '>', $fresh->id)
            ->exists();

        return $superseded ? null : $fresh;
    }

    private function deliver(Order $order, string $step, string $channel): bool
    {
        $student = $order->student;
        $phone = WhatsAppNumber::normalize($student->whatsapp);
        $status = 'sending';
        $error = null;

        if ($channel === 'whatsapp' && ! $this->kirimdev->configured()) {
            // Nothing is recorded, so the message goes out once kirimdev is set up.
            Log::warning('Follow-up WhatsApp skipped: kirimdev belum diatur', ['order' => $order->number]);

            return false;
        }

        if ($channel === 'email' && ! filter_var($student->email, FILTER_VALIDATE_EMAIL)) {
            [$status, $error] = ['skipped', 'Email pembeli tidak valid'];
        } elseif ($channel === 'whatsapp' && $phone === null) {
            [$status, $error] = ['skipped', 'Nomor WhatsApp pembeli tidak valid'];
        }

        try {
            $row = OrderFollowUp::create([
                'order_id' => $order->id,
                'step' => $step,
                'channel' => $channel,
                'status' => $status,
                'voucher_id' => $this->resolve($order, $step)['offer']['voucher']->id ?? null,
                'error' => $error,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Another run got there first.
            return false;
        }

        if ($status !== 'sending') {
            return false;
        }

        $this->send($row, $order);

        return true;
    }

    private function send(OrderFollowUp $row, Order $order): void
    {
        $resolved = $this->resolve($order, $row->step, $row);
        $voucher = $resolved['offer']['voucher'] ?? null;
        $url = self::resumeUrl($order, $row->isBulk() ? 'bulk' : $row->step, $row->channel, $voucher ?? $resolved['carry']);
        // A bulk send reuses the one-day wording: it reaches buyers whose order is at least that old.
        $copyStep = $row->isBulk() ? OrderFollowUp::STEP_1D : $row->step;
        $attempts = $row->attempts + 1;

        try {
            $result = $row->channel === 'email'
                ? $this->sendEmail($order, $copyStep, $url, $resolved)
                : $this->sendWhatsApp($row, $order, $copyStep, $url, $resolved, $attempts);
        } catch (Throwable $e) {
            report($e);
            $result = ['ok' => false, 'id' => null, 'error' => Str::limit($e::class.': '.$e->getMessage(), 300), 'retry' => true];
        }

        $row->update($result['ok']
            ? ['status' => 'sent', 'attempts' => $attempts, 'external_id' => $result['id'], 'error' => null, 'sent_at' => now(), 'voucher_id' => $voucher?->id]
            : [
                'status' => $result['retry'] && $attempts < (int) config('followup.max_attempts') ? 'queued' : 'failed',
                'attempts' => $attempts,
                'error' => $result['error'],
                'voucher_id' => $voucher?->id,
            ]);
    }

    /** @return array{ok: bool, id: ?string, error: ?string, retry: bool} */
    private function sendEmail(Order $order, string $step, string $url, array $resolved): array
    {
        Mail::to($order->student->email, $order->student->name)
            ->send(new UnpaidOrderFollowUpMail($order, $step, $url, $resolved['total'], $resolved['offer']));

        return ['ok' => true, 'id' => null, 'error' => null, 'retry' => false];
    }

    /** @return array{ok: bool, id: ?string, error: ?string, retry: bool} */
    private function sendWhatsApp(OrderFollowUp $row, Order $order, string $copyStep, string $url, array $resolved, int $attempts): array
    {
        $phone = WhatsAppNumber::normalize($order->student->whatsapp);

        if ($phone === null) {
            return ['ok' => false, 'id' => null, 'error' => 'Nomor WhatsApp pembeli tidak valid', 'retry' => false];
        }

        $first = Str::before(trim($order->student->name), ' ') ?: 'Kak';
        $title = $order->purchaseTitle();
        $total = UnpaidOrderFollowUpMail::rupiah($resolved['total']);
        $offer = $resolved['offer'];
        $withVoucher = $copyStep === OrderFollowUp::STEP_1D && $offer !== null;

        // Body variables, in the order of docs/followup-whatsapp-templates.md.
        $params = $withVoucher
            ? [
                $first,
                $title,
                $offer['voucher']->code,
                UnpaidOrderFollowUpMail::rupiah($offer['discount']),
                $total,
                $offer['voucher']->ends_at
                    ? 'sampai '.$offer['voucher']->ends_at->timezone(config('app.display_timezone'))->locale('id')->translatedFormat('j F Y, H:i').' WIB'
                    : 'selama masih tersedia',
                $url,
            ]
            : [$first, $title, $total, $url];

        return $this->kirimdev->sendTemplate(
            $phone,
            FollowUpSettings::template($copyStep, $withVoucher),
            $params,
            "followup-{$order->id}-{$row->step}-whatsapp-{$attempts}",
        );
    }

    /**
     * What this buyer is offered right now: the step's voucher if it still
     * holds for this order (offer), else the order's own voucher kept in the
     * link (carry), and the total they would pay.
     *
     * @return array{offer: ?array{voucher: Voucher, discount: int, total: int}, carry: ?Voucher, total: int}
     */
    private function resolve(Order $order, string $step, ?OrderFollowUp $row = null): array
    {
        $subtotal = $order->subtotalAmount();
        $email = $order->student->email;
        $course = $order->course;

        // A bulk send carries the voucher the team picked for it; the automatic steps use their setting.
        $offered = $row?->isBulk()
            ? ($row->voucher_id ? Voucher::find($row->voucher_id) : null)
            : (($id = FollowUpSettings::voucherId($step)) ? Voucher::find($id) : null);

        if ($offered !== null) {
            try {
                $quote = $this->vouchers->quoteFor($offered, $course, $subtotal, $email);

                if ($quote['discount'] > 0) {
                    return ['offer' => ['voucher' => $offered, 'discount' => $quote['discount'], 'total' => $quote['total']], 'carry' => null, 'total' => $quote['total']];
                }
            } catch (VoucherException $e) {
                // Expired, used up or not for this class: the message goes out without it.
                Log::info('Voucher follow-up tidak dipakai', ['order' => $order->number, 'voucher' => $offered->code, 'reason' => $e->errorCode]);
            }
        }

        if ($order->voucher_id !== null && $order->voucher !== null) {
            try {
                $quote = $this->vouchers->quoteFor($order->voucher, $course, $subtotal, $email);

                return ['offer' => null, 'carry' => $order->voucher, 'total' => $quote['total']];
            } catch (VoucherException) {
                // The order's own voucher no longer holds; the buyer pays the full price.
            }
        }

        return ['offer' => null, 'carry' => null, 'total' => $subtotal];
    }

    /** Soft failures get another go; a row stuck mid-send is not resent blindly (an email may already be out). */
    private function retryPending(): int
    {
        OrderFollowUp::where('status', 'sending')->where('updated_at', '<', now()->subMinutes(10))->get()->each(
            fn (OrderFollowUp $row) => $row->update($row->channel === 'whatsapp'
                // kirimdev takes an idempotency key, so asking again cannot duplicate it.
                ? ['status' => 'queued']
                : ['status' => 'failed', 'error' => 'Terhenti saat mengirim; tidak dikirim ulang agar tidak dobel'])
        );

        $tried = 0;

        OrderFollowUp::where('status', 'queued')
            ->where('updated_at', '<', now()->subMinute())
            ->orderBy('id')
            ->limit(20)
            ->get()
            ->each(function (OrderFollowUp $row) use (&$tried) {
                $tried += (int) $this->sendQueued($row);
            });

        return $tried;
    }

    /** Claims one waiting row and sends it, unless the buyer paid or the step's window closed meanwhile. */
    private function sendQueued(OrderFollowUp $row): bool
    {
        $claimed = OrderFollowUp::whereKey($row->id)->where('status', 'queued')->update(['status' => 'sending', 'updated_at' => now()]);

        if ($claimed === 0) {
            return false;
        }

        $row->refresh();
        $order = $row->order ? $this->recheck($row->order) : null;

        // Bulk sends have no time window; the automatic steps must still be the one due.
        if ($order === null || (! $row->isBulk() && $this->dueStep($order) !== $row->step)) {
            $row->update(['status' => 'skipped', 'error' => 'Pesanan sudah dibayar, diganti pesanan baru, atau lewat batas waktu']);

            return false;
        }

        $this->send($row, $order);

        return true;
    }
}
