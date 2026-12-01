<?php

namespace Tests\Feature\Lms;

use App\Enums\CourseStatus;
use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Mail\UnpaidOrderFollowUpMail;
use App\Models\AppSetting;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Order;
use App\Models\OrderFollowUp;
use App\Models\Student;
use App\Models\User;
use App\Models\Voucher;
use App\Services\Lms\FollowUpSettings;
use App\Services\Lms\UnpaidFollowUps;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

class BulkFollowUpTest extends TestCase
{
    use RefreshDatabase;

    private Course $course;

    /** @var list<mixed> kirimdev answers for the next sends; empty means accepted. */
    private array $kirimdev = [];

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-10 10:00:00');
        Mail::fake();
        config([
            'doku.client_id' => null,
            'kirimdev.api_key' => 'kd-test',
            'kirimdev.phone_number_id' => 'PNID-1',
            'lms.frontend_url' => 'https://academy.test',
            'voucher.min_charge' => 10000,
        ]);
        Http::fake(['api.kirimdev.com/*' => fn () => array_shift($this->kirimdev) ?? Http::response(['data' => ['id' => 'msg-1', 'status' => 'accepted']], 202)]);

        $this->course = Course::create(['slug' => 'kelas-online-ac', 'title' => 'Kelas AC Mobil', 'price' => 99000, 'status' => CourseStatus::Published]);
        AppSetting::put(FollowUpSettings::LIVE_SINCE, now()->subDays(30)->toIso8601String());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function order(int $daysAgo, array $over = [], ?Student $student = null): Order
    {
        $student ??= Student::create(['name' => 'Budi Santoso', 'email' => 'budi'.Student::count().'@example.test', 'whatsapp' => '081234567890']);

        $order = Order::create($over + [
            'number' => 'PA'.uniqid(), 'student_id' => $student->id, 'course_id' => $this->course->id,
            'amount' => 99000, 'subtotal' => 99000, 'status' => OrderStatus::Expired, 'gateway' => 'doku',
        ]);
        $order->forceFill(['created_at' => now()->subDays($daysAgo)])->save();

        return $order;
    }

    private function bulk(array $orders, array $channels = ['email', 'whatsapp'], ?Voucher $voucher = null): array
    {
        return app(UnpaidFollowUps::class)->queueBulk(collect($orders), $channels, $voucher, null);
    }

    public function test_sends_email_and_whatsapp_to_old_unpaid_orders_even_with_automatic_steps_off(): void
    {
        $order = $this->order(10);

        $result = $this->bulk([$order]);

        $this->assertSame(['email' => 1, 'whatsapp' => 1], $result['queued']);
        $this->assertSame(['email' => 'sent', 'whatsapp' => 'sent'], $order->followUps()->pluck('status', 'channel')->all());
        $this->assertStringStartsWith(OrderFollowUp::BULK_PREFIX, $order->followUps()->value('step'));
        $this->assertNotNull($order->fresh()->followed_up_at);
        Mail::assertSent(UnpaidOrderFollowUpMail::class, fn (UnpaidOrderFollowUpMail $mail) => $mail->step === '1d'
            && str_contains($mail->url, 'utm_campaign=unpaid_bulk')
            && str_contains($mail->url, 'utm_medium=email'));
        Http::assertSent(function (Request $request) {
            $params = collect($request['template']['components'][0]['parameters'])->pluck('text')->all();

            return $request['template']['name'] === 'academy_pesanan_1hari'
                && $params[0] === 'Budi'
                && str_contains($params[3], 'utm_campaign=unpaid_bulk');
        });
    }

    public function test_paid_superseded_and_bad_address_orders_are_skipped_and_counted(): void
    {
        $paid = $this->order(5, ['status' => OrderStatus::Paid]);

        $owner = Student::create(['name' => 'Sari', 'email' => 'sari@example.test', 'whatsapp' => '081211112222']);
        $older = $this->order(6, [], $owner);
        $newer = $this->order(4, [], $owner);

        $opened = $this->order(5);
        Enrollment::create(['student_id' => $opened->student_id, 'course_id' => $this->course->id, 'source' => 'doku', 'granted_at' => now()]);

        $badEmail = $this->order(5, [], Student::create(['name' => 'Tono', 'email' => 'bukan-email', 'whatsapp' => '12']));

        $result = $this->bulk([$paid, $older, $newer, $opened, $badEmail]);

        $this->assertSame(['email' => 1, 'whatsapp' => 1], $result['queued']);
        $this->assertSame(2, $result['skipped']['sudah dibayar atau sudah punya akses']);
        $this->assertSame(1, $result['skipped']['ada pesanan lebih baru untuk kelas yang sama']);
        $this->assertSame(1, $result['skipped']['Email: email tidak valid']);
        $this->assertSame(1, $result['skipped']['WA: nomor WhatsApp tidak valid']);
        $this->assertSame(2, $newer->followUps()->count());
        $this->assertSame(0, $older->followUps()->count());
        $this->assertNull($badEmail->fresh()->followed_up_at);
    }

    public function test_the_same_buyer_is_not_messaged_twice_within_a_day(): void
    {
        $order = $this->order(5);

        $this->bulk([$order]);
        $again = $this->bulk([$order]);

        $this->assertSame(['email' => 0, 'whatsapp' => 0], $again['queued']);
        $this->assertSame(1, $again['skipped']['Email: sudah dikirimi dalam 24 jam terakhir']);
        Mail::assertSent(UnpaidOrderFollowUpMail::class, 1);

        Carbon::setTestNow(now()->addHours(25));
        $later = $this->bulk([$order]);

        $this->assertSame(['email' => 1, 'whatsapp' => 1], $later['queued']);
        Mail::assertSent(UnpaidOrderFollowUpMail::class, 2);
    }

    public function test_an_automatic_follow_up_also_counts_for_the_cooldown(): void
    {
        $order = $this->order(1);
        OrderFollowUp::create(['order_id' => $order->id, 'step' => '1d', 'channel' => 'whatsapp', 'status' => 'sent', 'sent_at' => now()]);

        $result = $this->bulk([$order]);

        $this->assertSame(['email' => 1, 'whatsapp' => 0], $result['queued']);
    }

    public function test_the_picked_voucher_goes_in_both_messages(): void
    {
        $voucher = Voucher::create(['code' => 'BALIK25', 'label' => 'Diskon untuk kamu', 'type' => 'fixed', 'amount' => 25000]);
        $order = $this->order(5);

        $this->bulk([$order], ['email', 'whatsapp'], $voucher);

        $this->assertSame([$voucher->id], $order->followUps()->pluck('voucher_id')->unique()->values()->all());
        Mail::assertSent(UnpaidOrderFollowUpMail::class, fn (UnpaidOrderFollowUpMail $mail) => $mail->offer !== null
            && $mail->offer['voucher']->code === 'BALIK25'
            && str_contains($mail->url, 'voucher=BALIK25'));
        Http::assertSent(function (Request $request) {
            $params = collect($request['template']['components'][0]['parameters'])->pluck('text')->all();

            return $request['template']['name'] === 'academy_pesanan_1hari_voucher'
                && $params[2] === 'BALIK25'
                && $params[4] === 'Rp74.000';
        });
    }

    public function test_a_voucher_that_does_not_hold_is_left_out(): void
    {
        $voucher = Voucher::create(['code' => 'USAI', 'label' => 'Lama', 'type' => 'fixed', 'amount' => 25000, 'ends_at' => now()->subDay()]);
        $order = $this->order(5);

        $this->bulk([$order], ['email'], $voucher);

        Mail::assertSent(UnpaidOrderFollowUpMail::class, fn (UnpaidOrderFollowUpMail $mail) => $mail->offer === null && ! str_contains($mail->url, 'voucher='));
    }

    public function test_whatsapp_without_kirimdev_is_skipped_and_email_still_goes(): void
    {
        config(['kirimdev.api_key' => null]);
        $order = $this->order(5);

        $result = $this->bulk([$order]);

        $this->assertSame(['email' => 1, 'whatsapp' => 0], $result['queued']);
        $this->assertSame(1, $result['skipped']['WA: WhatsApp (kirimdev) belum diatur']);
        Http::assertNothingSent();
    }

    public function test_a_soft_whatsapp_failure_is_retried_by_the_scheduled_run_despite_the_order_age(): void
    {
        $this->kirimdev = [Http::response(['error' => ['code' => 'rate_limited', 'message' => 'slow down']], 429)];
        $order = $this->order(20);

        $this->bulk([$order], ['whatsapp']);
        $this->assertSame('queued', $order->followUps()->value('status'));

        Carbon::setTestNow(now()->addMinutes(2));
        app(UnpaidFollowUps::class)->run();

        $this->assertSame('sent', $order->followUps()->value('status'));
    }

    public function test_panel_bulk_action_for_admin_and_manager_on_the_unpaid_list(): void
    {
        Filament::setCurrentPanel('admin');
        $order = $this->order(5);

        foreach ([UserRole::Admin, UserRole::Manager] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]));

            Livewire::test(ListOrders::class)
                ->set('activeTab', 'unpaid')
                ->assertTableBulkActionVisible('bulkFollowUp');
        }

        Livewire::test(ListOrders::class)
            ->set('activeTab', 'paid')
            ->assertTableBulkActionHidden('bulkFollowUp');

        Livewire::test(ListOrders::class)
            ->set('activeTab', 'unpaid')
            ->callTableBulkAction('bulkFollowUp', [$order], data: ['channels' => ['email'], 'voucher_id' => null])
            ->assertHasNoTableBulkActionErrors()
            ->assertNotified('1 email sedang dikirim');

        $this->assertSame(['email' => 'sent'], $order->followUps()->pluck('status', 'channel')->all());
    }

    public function test_panel_refuses_more_than_the_limit(): void
    {
        Filament::setCurrentPanel('admin');
        $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));
        config(['followup.bulk_max_orders' => 1]);
        $orders = [$this->order(5), $this->order(6)];

        Livewire::test(ListOrders::class)
            ->set('activeTab', 'unpaid')
            ->callTableBulkAction('bulkFollowUp', $orders, data: ['channels' => ['email']])
            ->assertNotified('Terlalu banyak pesanan');

        $this->assertSame(0, OrderFollowUp::count());
        Mail::assertNothingSent();
    }
}
