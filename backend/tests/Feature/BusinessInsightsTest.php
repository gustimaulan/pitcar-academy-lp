<?php

namespace Tests\Feature;

use App\Enums\CourseStatus;
use App\Enums\OrderStatus;
use App\Models\Course;
use App\Models\Order;
use App\Models\OrderFollowUp;
use App\Models\PageVisit;
use App\Models\Student;
use App\Models\Voucher;
use App\Services\Ai\BusinessTools;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsLeadPayload;
use Tests\TestCase;

class BusinessInsightsTest extends TestCase
{
    use BuildsLeadPayload;
    use RefreshDatabase;

    private Course $course;

    private Student $student;

    private int $orders = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-25 10:00', 'Asia/Jakarta'));
        $this->course = Course::create(['title' => 'Kelas AC', 'slug' => 'kelas-online-ac', 'price' => 99000, 'status' => CourseStatus::Published]);
        $this->student = Student::create(['name' => 'Budi', 'email' => 'budi@example.test']);
    }

    private function visit(string $visitor, string $path, array $over = []): void
    {
        PageVisit::create($over + [
            'id' => (string) Str::uuid(), 'visitor_id' => $visitor, 'visit_date' => '2026-11-25', 'path' => $path,
            'source' => 'meta', 'device' => 'mobile', 'duration_seconds' => 30, 'started_at' => now(),
        ]);
        $this->travel(1)->seconds();
    }

    private function order(OrderStatus $status, array $over = []): Order
    {
        return Order::create($over + [
            'number' => 'PA'.str_pad((string) ++$this->orders, 14, '0', STR_PAD_LEFT), 'student_id' => $this->student->id, 'course_id' => $this->course->id,
            'amount' => 99000, 'status' => $status, 'paid_at' => $status === OrderStatus::Paid ? now() : null,
            'attribution' => ['landing_page' => 'https://pitcar.academy/kelas-online-ac/?utm_campaign=ac-nov', 'utm_campaign' => 'ac-nov', 'fbclid' => 'x', 'user_agent' => 'Mozilla (iPhone)'],
        ]);
    }

    private function tool(string $tool, array $input = []): array
    {
        return json_decode(app(BusinessTools::class)->run($tool, $input + ['from' => '2026-11-20', 'to' => '2026-11-25']), true);
    }

    public function test_the_funnel_follows_visitors_to_payment_by_source_and_landing_page(): void
    {
        [$a, $b, $c] = [(string) Str::uuid(), (string) Str::uuid(), (string) Str::uuid()];
        // a: ad page, then checkout. b: ad page and gone in 3 seconds. c: Google, home page only.
        $this->visit($a, '/kelas-online-ac/', ['utm_campaign' => 'ac-nov']);
        $this->visit($a, '/checkout/', ['utm_campaign' => 'ac-nov']);
        $this->visit($b, '/kelas-online-ac/', ['duration_seconds' => 3, 'utm_campaign' => 'ac-nov']);
        $this->visit($c, '/', ['source' => 'google', 'device' => 'desktop', 'referrer_host' => 'google.com']);
        $this->order(OrderStatus::Paid);
        $this->order(OrderStatus::Expired);

        $all = $this->tool('funnel')['rows'][0];
        $this->assertSame([3, 1, 2, 1, 99000], [$all['visitors'], $all['reached_checkout'], $all['orders'], $all['paid'], $all['revenue']]);
        $this->assertSame(0.5, $all['pay_rate']);

        $meta = collect($this->tool('funnel', ['by' => 'source'])['rows'])->firstWhere('key', 'meta');
        $this->assertSame([2, 1, 2, 1], [$meta['visitors'], $meta['reached_checkout'], $meta['orders'], $meta['paid']]);
        $this->assertSame(2, collect($this->tool('funnel', ['by' => 'device'])['rows'])->firstWhere('key', 'mobile')['orders']);

        $page = collect($this->tool('landing_pages')['pages'])->firstWhere('page', '/kelas-online-ac/');
        $this->assertSame([2, 1, 2, 1], [$page['visitors'], $page['reached_checkout'], $page['orders'], $page['paid']]);
        $this->assertSame(0.5, $page['left_within_10s']);
        $this->assertSame(0.5, $page['opened_another_page']);

        $who = $this->tool('visitor_insights');
        $this->assertSame(3, $who['visitors']);
        $this->assertSame(4, $who['views']);
        $this->assertSame('google.com', $who['referrer_sites'][0]['site']);
        $campaign = collect($who['utm_campaigns'])->firstWhere('utm_campaign', 'ac-nov');
        $this->assertSame([2, 1, 2, 1], [$campaign['visitors'], $campaign['reached_checkout'], $campaign['orders'], $campaign['paid']]);
        $this->assertSame(4, array_sum($who['views_by_hour_wib']));

        $trend = $this->tool('traffic_trend', ['by' => 'day']);
        $this->assertCount(6, $trend['periods']);
        $this->assertSame(3, end($trend['periods'])['visitors']);
    }

    public function test_visitor_insights_break_down_by_utm_term_and_utm_content(): void
    {
        [$a, $b, $c] = [(string) Str::uuid(), (string) Str::uuid(), (string) Str::uuid()];
        $tags = ['utm_campaign' => 'ac-nov', 'utm_term' => 'video-1', 'utm_content' => '120211'];
        // a: video-1 to checkout. b: video-1, ad page only. c: video-2 to checkout.
        $this->visit($a, '/kelas-online-ac/', $tags);
        $this->visit($a, '/checkout/', $tags);
        $this->visit($b, '/kelas-online-ac/', $tags);
        $this->visit($c, '/kelas-online-ac/', ['utm_campaign' => 'ac-nov', 'utm_term' => 'video-2']);
        $this->visit($c, '/checkout/', ['utm_campaign' => 'ac-nov', 'utm_term' => 'video-2']);
        $attribution = fn (array $more) => ['attribution' => ['utm_campaign' => 'ac-nov', 'user_agent' => 'Mozilla (iPhone)', ...$more]];
        $this->order(OrderStatus::Paid, $attribution(['utm_term' => 'video-1', 'utm_content' => '120211']));
        $this->order(OrderStatus::Expired, $attribution(['utm_term' => 'video-1', 'utm_content' => '120211']));
        $this->order(OrderStatus::Paid, ['amount' => 74000] + $attribution(['utm_term' => 'video-2']));
        // From before visits kept the term: an order with no visitors behind it.
        $this->order(OrderStatus::Paid, $attribution(['utm_term' => 'video-lama']));
        // Blank terms make no row.
        $this->order(OrderStatus::Pending, $attribution(['utm_term' => '']));

        $who = $this->tool('visitor_insights');
        $terms = collect($who['utm_terms'])->keyBy('utm_term');

        $this->assertSame(['video-1', 'video-2', 'video-lama'], $terms->keys()->all());
        $row = fn (array $r) => [$r['visitors'], $r['reached_checkout'], $r['orders'], $r['paid'], $r['revenue']];
        $this->assertSame([2, 1, 2, 1, 99000], $row($terms['video-1']));
        $this->assertSame(0.5, $terms['video-1']['checkout_rate']);
        $this->assertSame(0.5, $terms['video-1']['pay_rate']);
        $this->assertSame([1, 1, 1, 1, 74000], $row($terms['video-2']));
        $this->assertSame([0, 0, 1, 1, 99000], $row($terms['video-lama']));
        $this->assertNull($terms['video-lama']['conversion']);

        // A numeric ad id stays a label, not a number.
        $this->assertSame([['utm_content' => '120211', 'visitors' => 2, 'reached_checkout' => 1, 'orders' => 2, 'paid' => 1]],
            collect($who['utm_contents'])->map(fn ($r) => array_slice($r, 0, 5, true))->all());

        $this->assertCount(1, $who['utm_campaigns']);
        $this->assertSame(['utm_campaign' => 'ac-nov', 'visitors' => 3, 'reached_checkout' => 2, 'orders' => 5, 'paid' => 3, 'revenue' => 272000],
            array_slice($who['utm_campaigns'][0], 0, 6, true));
    }

    public function test_vouchers_and_follow_ups_show_what_they_brought_in(): void
    {
        $voucher = Voucher::create(['code' => 'BALIK25', 'label' => 'Diskon', 'type' => 'fixed', 'amount' => 25000, 'quota' => 10, 'is_active' => true]);
        $this->order(OrderStatus::Paid, ['voucher_id' => $voucher->id, 'discount' => 25000, 'amount' => 74000]);
        $this->order(OrderStatus::Paid);

        $v = $this->tool('vouchers');
        $this->assertSame([2, 1, 25000], [$v['paid_orders'], $v['paid_with_voucher'], $v['discount_given']]);
        $this->assertSame(9, $v['vouchers'][0]['remaining']);
        $this->assertSame(74000, $v['vouchers'][0]['in_range']['revenue']);

        // Two unpaid orders get the 1-hour message; one pays after it.
        $paidLater = $this->order(OrderStatus::Pending, ['created_at' => now()->subHours(3)]);
        $stillOpen = $this->order(OrderStatus::Pending, ['created_at' => now()->subHours(3)]);
        foreach ([$paidLater, $stillOpen] as $o) {
            OrderFollowUp::create(['order_id' => $o->id, 'step' => '1h', 'channel' => 'email', 'status' => 'sent', 'sent_at' => now()->subHours(2)]);
        }
        OrderFollowUp::create(['order_id' => $stillOpen->id, 'step' => '1h', 'channel' => 'whatsapp', 'status' => 'failed']);
        $paidLater->update(['status' => OrderStatus::Paid, 'paid_at' => now()]);

        $f = $this->tool('follow_ups');
        $step = $f['automatic'][0];
        $this->assertSame([2, 1, 99000], [$step['orders_reached'], $step['paid_after'], $step['revenue_recovered']]);
        $this->assertSame(['sent' => 2], $step['messages']['email']);
        $this->assertSame(['failed' => 1], $step['messages']['whatsapp']);
        $this->assertEquals(2, $step['median_hours_to_pay']);
    }

    public function test_leads_are_summarised_by_campaign_and_status(): void
    {
        Queue::fake();
        $this->postJson('/api/leads', $this->leadPayload())->assertCreated();

        $leads = $this->tool('leads');
        $this->assertSame(1, $leads['leads']);
        $this->assertSame(['new' => 1], $leads['by_status']);
        $this->assertCount(1, $leads['recent']);
    }
}
