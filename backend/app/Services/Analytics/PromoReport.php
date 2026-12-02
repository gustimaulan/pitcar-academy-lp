<?php

namespace App\Services\Analytics;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\OrderFollowUp;
use App\Models\Voucher;
use App\Services\Lms\FollowUpSettings;
use Carbon\CarbonImmutable;

/**
 * What vouchers and unpaid-order follow-ups bring in over a range of days.
 * A follow-up "recovers" an order when the order was paid after that
 * follow-up was sent; an order followed up at 1 hour and 1 day counts at both.
 */
class PromoReport
{
    public function __construct(public readonly CarbonImmutable $from, public readonly CarbonImmutable $to) {}

    public static function for(OnlineReport $report): self
    {
        return new self($report->from, $report->to);
    }

    public function vouchers(): array
    {
        $range = [$this->from->utc(), $this->to->utc()];
        $paid = Order::where('status', OrderStatus::Paid)->whereBetween('paid_at', $range);
        $made = Order::whereNotNull('voucher_id')->whereBetween('created_at', $range)
            ->selectRaw('voucher_id, count(*) as n')->groupBy('voucher_id')->pluck('n', 'voucher_id');
        $used = (clone $paid)->whereNotNull('voucher_id')
            ->selectRaw('voucher_id, count(*) as n, coalesce(sum(discount),0) as discount, coalesce(sum(amount),0) as revenue')
            ->groupBy('voucher_id')->get()->keyBy('voucher_id');
        $allPaid = (clone $paid)->count();

        $vouchers = Voucher::withUsage()->with('courses:id,title')->orderByDesc('id')->limit(50)->get()
            ->map(fn (Voucher $v) => [
                'code' => $v->code,
                'label' => $v->label,
                'value' => $v->amountLabel(),
                'max_discount' => $v->max_discount,
                'min_subtotal' => $v->min_subtotal,
                'courses' => $v->courses->isEmpty() ? 'semua kelas' : $v->courses->pluck('title')->all(),
                'active' => $v->is_active,
                'usable_now' => $v->isCurrentlyUsable(),
                'shown_at_checkout' => $v->show_at_checkout,
                'starts_at' => $this->time($v->starts_at),
                'ends_at' => $this->time($v->ends_at),
                'quota' => $v->quota,
                'used_all_time' => $v->usedCount(),
                'remaining' => $v->remaining(),
                'in_range' => [
                    'orders_made' => (int) ($made[$v->id] ?? 0),
                    'paid' => (int) ($used[$v->id]->n ?? 0),
                    'discount_given' => (int) ($used[$v->id]->discount ?? 0),
                    'revenue' => (int) ($used[$v->id]->revenue ?? 0),
                ],
            ])->all();

        return [
            'paid_orders' => $allPaid,
            'paid_with_voucher' => $n = (int) $used->sum('n'),
            'share_with_voucher' => $allPaid ? round($n / $allPaid, 4) : null,
            'discount_given' => (int) $used->sum('discount'),
            'revenue_with_voucher' => (int) $used->sum('revenue'),
            'vouchers' => $vouchers,
        ];
    }

    public function followUps(): array
    {
        $range = [$this->from->utc(), $this->to->utc()];
        $rows = OrderFollowUp::whereBetween('created_at', $range)->with('order:id,status,paid_at,amount')->get();
        $stepOf = fn (OrderFollowUp $f) => $f->isBulk() ? 'bulk' : $f->step;

        $steps = $rows->groupBy($stepOf)->map(function ($group, $step) {
            $sent = $group->where('status', 'sent');
            // The first message of this step each order got, then whether it was paid after.
            $orders = $sent->groupBy('order_id')->map(fn ($g) => ['order' => $g->first()->order, 'sent_at' => $g->min('sent_at'), 'voucher' => $g->whereNotNull('voucher_id')->isNotEmpty()]);
            $recovered = $orders->filter(fn ($o) => $o['order']?->status === OrderStatus::Paid && $o['order']->paid_at && $o['sent_at'] && $o['order']->paid_at->gt($o['sent_at']));

            return [
                'step' => match ($step) {
                    OrderFollowUp::STEP_1H => '1 jam setelah pesan',
                    OrderFollowUp::STEP_1D => '1 hari setelah pesan',
                    default => 'kirim massal dari daftar pesanan',
                },
                'messages' => $group->groupBy('channel')->map(fn ($c) => $c->countBy('status')->all())->all(),
                'orders_reached' => $orders->count(),
                'with_voucher' => $orders->where('voucher', true)->count(),
                'paid_after' => $recovered->count(),
                'recovery_rate' => $orders->count() ? round($recovered->count() / $orders->count(), 4) : null,
                'revenue_recovered' => (int) $recovered->sum(fn ($o) => $o['order']->amount),
                'median_hours_to_pay' => $recovered->isEmpty() ? null
                    : round($recovered->map(fn ($o) => $o['sent_at']->diffInMinutes($o['order']->paid_at) / 60)->median(), 1),
            ];
        })->values()->all();

        $manual = Order::whereBetween('followed_up_at', $range)->get(['status', 'paid_at', 'followed_up_at', 'amount']);
        $manualPaid = $manual->filter(fn (Order $o) => $o->status === OrderStatus::Paid && $o->paid_at?->gt($o->followed_up_at));

        return [
            'switched_on' => collect(OrderFollowUp::STEPS)->mapWithKeys(fn ($s) => [$s => FollowUpSettings::channels($s)])->all(),
            'unpaid_orders_made' => Order::unpaid()->whereBetween('created_at', $range)->count(),
            'automatic' => $steps,
            'marked_followed_up_by_team' => ['orders' => $manual->count(), 'paid_after' => $manualPaid->count(), 'revenue' => (int) $manualPaid->sum('amount')],
        ];
    }

    private function time($value): ?string
    {
        return $value ? CarbonImmutable::parse($value)->setTimezone(config('app.display_timezone'))->format('Y-m-d H:i') : null;
    }
}
