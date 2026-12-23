<?php

namespace App\Services\Analytics;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\PageVisit;
use App\Support\TrafficSource;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Where visitors go between the first page and payment, over a range of days
 * in the display timezone. Visits come from page_visits; orders are DOKU
 * orders created in the range, matched to visits by the attribution the
 * checkout sent (first page of the session, utm tags, browser).
 */
class FunnelReport
{
    private ?Collection $ordersCache = null;

    public function __construct(public readonly CarbonImmutable $from, public readonly CarbonImmutable $to) {}

    public static function for(OnlineReport $report): self
    {
        return new self($report->from, $report->to);
    }

    /**
     * Visitors → reached checkout → order made → paid, overall or split by
     * source or device. A visitor who came twice from different sources is
     * counted under both.
     */
    public function funnel(string $by = 'none'): array
    {
        $column = in_array($by, ['source', 'device'], true) ? $by : null;
        $ownHost = TrafficSource::host(config('lms.frontend_url'));

        $visits = $this->visits()
            ->selectRaw(($column ?? "'all'").' as k, count(distinct visitor_id) as visitors, count(distinct case when path like ? then visitor_id end) as checkout', ['/checkout%'])
            ->when($column, fn ($q) => $q->groupBy($column))
            ->get()
            ->keyBy('k');

        $orders = $this->orders()->groupBy(fn (Order $o) => match ($column) {
            'source' => TrafficSource::classify((array) $o->attribution, $ownHost),
            'device' => self::device($o->attribution['user_agent'] ?? null) ?? 'unknown',
            default => 'all',
        });

        return $visits->keys()->merge($orders->keys())->unique()
            ->map(function ($key) use ($visits, $orders, $column) {
                $v = $visits[$key] ?? null;
                $o = $orders[$key] ?? collect();

                return [
                    'key' => $key,
                    'label' => match ($column) {
                        'source' => TrafficSource::label($key),
                        'device' => self::deviceLabel($key),
                        default => 'Semua',
                    },
                    ...$this->steps((int) ($v->visitors ?? 0), (int) ($v->checkout ?? 0), $o),
                ];
            })
            ->sortByDesc('visitors')
            ->values()
            ->all();
    }

    /**
     * Each entry page (the first page a visitor opened in the range): how
     * many came in there, how long they stayed on it, how many left at once,
     * how many went on to checkout, and the orders whose session began there.
     */
    public function landingPages(int $limit = 15): array
    {
        $entries = [];

        foreach ($this->visits()->select(['visitor_id', 'path', 'duration_seconds'])->orderBy('started_at')->toBase()->cursor() as $v) {
            $path = self::path($v->path);
            $entries[$v->visitor_id] ??= ['path' => $path, 'seconds' => (int) $v->duration_seconds, 'views' => 0, 'checkout' => false];
            $entries[$v->visitor_id]['views']++;
            $entries[$v->visitor_id]['checkout'] = $entries[$v->visitor_id]['checkout'] || self::isCheckout($path);
        }

        $byPath = collect($entries)->groupBy('path');
        $orders = $this->orders()->groupBy(fn (Order $o) => filled($o->attribution['landing_page'] ?? null) ? self::path($o->attribution['landing_page']) : '(tidak tercatat)');

        return $byPath->keys()->merge($orders->keys())->unique()
            ->map(function (string $path) use ($byPath, $orders) {
                $e = $byPath[$path] ?? collect();
                $n = $e->count();

                return [
                    'page' => $path,
                    ...$this->steps($n, $e->where('checkout', true)->count(), $orders[$path] ?? collect()),
                    'seconds_on_page' => $n ? (int) round($e->avg('seconds')) : null,
                    'left_within_10s' => $this->ratio($e->filter(fn ($x) => $x['views'] === 1 && $x['seconds'] < 10)->count(), $n),
                    'opened_another_page' => $this->ratio($e->where('views', '>', 1)->count(), $n),
                ];
            })
            ->sortByDesc('visitors')
            ->take($limit)
            ->values()
            ->all();
    }

    /**
     * Who the visitors are: device, returning or not, time spent, the hours
     * and days they come, sites that sent them, and each utm_campaign,
     * utm_term and utm_content with the orders it brought.
     */
    public function visitors(): array
    {
        $tz = config('app.display_timezone');
        $people = [];
        $hours = array_fill(0, 24, 0);
        $days = array_fill_keys(['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu', 'Minggu'], 0);
        $referrers = [];
        $utm = ['utm_campaign' => [], 'utm_term' => [], 'utm_content' => []];
        $views = 0;

        $query = $this->visits()->select(['visitor_id', 'visit_date', 'path', 'device', 'referrer_host', 'utm_campaign', 'utm_term', 'utm_content', 'duration_seconds', 'started_at']);

        foreach ($query->toBase()->cursor() as $v) {
            $views++;
            $at = CarbonImmutable::parse($v->started_at, 'UTC')->setTimezone($tz);
            $hours[$at->hour]++;
            $days[array_keys($days)[$at->dayOfWeekIso - 1]]++;

            $p = &$people[$v->visitor_id];
            $p ??= ['days' => [], 'seconds' => 0, 'device' => $v->device, 'checkout' => false];
            $p['days'][$v->visit_date] = true;
            $p['seconds'] += (int) $v->duration_seconds;
            $p['checkout'] = $p['checkout'] || self::isCheckout(self::path($v->path));
            unset($p);

            if ($v->referrer_host) {
                $referrers[$v->referrer_host][$v->visitor_id] = true;
            }
            foreach (array_keys($utm) as $key) {
                if ($v->{$key}) {
                    $utm[$key][$v->{$key}][$v->visitor_id] = true;
                }
            }
        }

        $people = collect($people);
        $total = $people->count();
        $orders = $this->orders();

        return [
            'visitors' => $total,
            'views' => $views,
            'views_per_visitor' => $total ? round($views / $total, 2) : null,
            'came_back_on_another_day' => $people->filter(fn ($p) => count($p['days']) > 1)->count(),
            'devices' => $people->groupBy('device')->map(fn ($g, $device) => [
                'device' => self::deviceLabel($device),
                'visitors' => $g->count(),
                'share' => $this->ratio($g->count(), $total),
                'reached_checkout' => $g->where('checkout', true)->count(),
            ])->values()->all(),
            'time_on_site' => collect(['< 10 detik' => [0, 10], '10-60 detik' => [10, 60], '1-3 menit' => [60, 180], '3-10 menit' => [180, 600], '> 10 menit' => [600, PHP_INT_MAX]])
                ->map(fn ($b, $label) => ['bucket' => $label, 'visitors' => $c = $people->filter(fn ($p) => $p['seconds'] >= $b[0] && $p['seconds'] < $b[1])->count(), 'share' => $this->ratio($c, $total)])
                ->values()->all(),
            'views_by_hour_wib' => $hours,
            'views_by_weekday' => $days,
            'referrer_sites' => collect($referrers)->map(fn ($set, $host) => ['site' => $host, 'visitors' => count($set)])
                ->sortByDesc('visitors')->take(10)->values()->all(),
            'utm_campaigns' => $this->byUtm('utm_campaign', $utm['utm_campaign'], $people, $orders),
            'utm_terms' => $this->byUtm('utm_term', $utm['utm_term'], $people, $orders),
            'utm_contents' => $this->byUtm('utm_content', $utm['utm_content'], $people, $orders),
        ];
    }

    /**
     * The funnel for each value of one utm tag: visitors from the visits that
     * carried it, orders from the attribution checkout sent. Orders from
     * before visits recorded the tag still show, with no visitors.
     *
     * @param  array<string, array<string, true>>  $visitors  value => visitor ids
     * @param  Collection<int, Order>  $orders
     */
    private function byUtm(string $key, array $visitors, Collection $people, Collection $orders): array
    {
        $orders = $orders->groupBy(fn (Order $o) => $o->attribution[$key] ?? null)->forget('');

        return collect(array_keys($visitors))->merge($orders->keys())->unique()
            ->map(fn ($name) => [
                $key => (string) $name,
                ...$this->steps(
                    count($visitors[$name] ?? []),
                    collect(array_keys($visitors[$name] ?? []))->filter(fn ($id) => $people[$id]['checkout'] ?? false)->count(),
                    $orders[$name] ?? collect(),
                ),
            ])
            ->sortByDesc('visitors')->take(20)->values()->all();
    }

    /** "/kelas-online-ac/" for any URL or path of that page. */
    public static function path(?string $url): string
    {
        $path = strtolower((string) parse_url(trim((string) $url), PHP_URL_PATH));
        $path = trim($path, '/');

        return $path === '' ? '/' : '/'.$path.'/';
    }

    private static function isCheckout(string $path): bool
    {
        return str_starts_with($path, '/checkout/');
    }

    /** The same rule the visit collector uses. */
    private static function device(?string $userAgent): ?string
    {
        if (blank($userAgent)) {
            return null;
        }

        return preg_match('/Mobi|Android|iPhone|iPad/i', $userAgent) ? 'mobile' : 'desktop';
    }

    private static function deviceLabel(?string $device): string
    {
        return match ($device) {
            'mobile' => 'HP',
            'desktop' => 'Komputer',
            default => 'Tidak tercatat',
        };
    }

    /** @param  Collection<int, Order>  $orders */
    private function steps(int $visitors, int $checkout, Collection $orders): array
    {
        $paid = $orders->where('status', OrderStatus::Paid);

        return [
            'visitors' => $visitors,
            'reached_checkout' => $checkout,
            'orders' => $orders->count(),
            'paid' => $paid->count(),
            'revenue' => (int) $paid->sum('amount'),
            'checkout_rate' => $this->ratio($checkout, $visitors),
            'order_rate' => $this->ratio($orders->count(), $checkout),
            'pay_rate' => $this->ratio($paid->count(), $orders->count()),
            'conversion' => $this->ratio($paid->count(), $visitors),
        ];
    }

    private function ratio(int $part, int $whole): ?float
    {
        return $whole ? round($part / $whole, 4) : null;
    }

    private function visits()
    {
        return PageVisit::query()->whereBetween('visit_date', [$this->from->toDateString(), $this->to->toDateString()]);
    }

    /** DOKU orders made in the range, whatever happened to them. */
    private function orders(): Collection
    {
        return $this->ordersCache ??= Order::query()
            ->whereBetween('created_at', [$this->from->utc(), $this->to->utc()])
            ->get(['id', 'status', 'amount', 'attribution']);
    }
}
