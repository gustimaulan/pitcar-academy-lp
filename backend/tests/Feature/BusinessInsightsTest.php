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
