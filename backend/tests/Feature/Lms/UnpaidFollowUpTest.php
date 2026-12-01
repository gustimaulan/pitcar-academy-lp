<?php

namespace Tests\Feature\Lms;

use App\Enums\CourseStatus;
use App\Enums\OrderStatus;
use App\Mail\UnpaidOrderFollowUpMail;
use App\Models\AppSetting;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Order;
use App\Models\OrderFollowUp;
use App\Models\Student;
use App\Models\Voucher;
use App\Services\Lms\FollowUpSettings;
use App\Services\Lms\UnpaidFollowUps;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class UnpaidFollowUpTest extends TestCase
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
        AppSetting::put(FollowUpSettings::LIVE_SINCE, now()->subDays(10)->toIso8601String());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function enable(string $step, bool $email = true, bool $whatsapp = true): void
    {
        FollowUpSettings::setEnabled($step, 'email', $email);
        FollowUpSettings::setEnabled($step, 'whatsapp', $whatsapp);
    }

    private function order(int $minutesAgo, array $over = [], ?Student $student = null): Order
    {
        $student ??= Student::create(['name' => 'Budi Santoso', 'email' => 'budi'.Student::count().'@example.test', 'whatsapp' => '081234567890']);

        $order = Order::create($over + [
            'number' => 'PA'.uniqid(), 'student_id' => $student->id, 'course_id' => $this->course->id,
            'amount' => 99000, 'subtotal' => 99000, 'status' => OrderStatus::Pending, 'gateway' => 'doku',
        ]);
        $order->forceFill(['created_at' => now()->subMinutes($minutesAgo)])->save();

        return $order;
    }

    private function tick(): int
    {
        return app(UnpaidFollowUps::class)->run();
    }

    private function voucher(array $over = []): Voucher
    {
        return Voucher::create($over + ['code' => 'BALIK25', 'label' => 'Diskon untuk kamu', 'type' => 'fixed', 'amount' => 25000]);
    }

    public function test_everything_is_off_by_default(): void
    {
        $this->order(90);

        $this->assertSame(0, $this->tick());
        $this->assertSame(0, OrderFollowUp::count());
        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_one_hour_step_sends_email_and_whatsapp_after_an_hour_not_before(): void
    {
        $this->enable('1h');
        $early = $this->order(45);
        $due = $this->order(61);

        $this->tick();

        $this->assertSame(0, $early->followUps()->count());
        $this->assertSame(['email' => 'sent', 'whatsapp' => 'sent'], $due->followUps()->pluck('status', 'channel')->all());
        $this->assertSame(['1h'], $due->followUps()->pluck('step')->unique()->values()->all());
        Mail::assertSent(UnpaidOrderFollowUpMail::class, 1);
        Http::assertSent(function (Request $request) {
            $params = collect($request['template']['components'][0]['parameters'])->pluck('text')->all();

            return $request['template']['name'] === 'academy_pesanan_1jam'
                && $params[0] === 'Budi'
                && $params[1] === 'Kelas AC Mobil'
                && $params[2] === 'Rp99.000'
                && str_contains($params[3], 'utm_campaign=unpaid_1h')
                && str_contains($params[3], 'utm_medium=whatsapp');
        });
    }

    public function test_nothing_is_sent_twice(): void
    {
        $this->enable('1h');
        $this->order(70);

        $this->tick();
        $this->tick();
        $this->tick();

        $this->assertSame(2, OrderFollowUp::count());
        Mail::assertSent(UnpaidOrderFollowUpMail::class, 1);
        Http::assertSentCount(1);
    }

    public function test_a_channel_switched_off_is_not_used(): void
    {
        $this->enable('1h', email: true, whatsapp: false);
        $order = $this->order(70);

        $this->tick();

        $this->assertSame(['email'], $order->followUps()->pluck('channel')->all());
        Http::assertNothingSent();
    }

    public function test_one_day_step_replaces_one_hour_step_and_never_both(): void
    {
        $this->enable('1h');
        $this->enable('1d');
        $order = $this->order(25 * 60);

        $this->tick();

        $this->assertSame(['1d'], $order->followUps()->pluck('step')->unique()->values()->all());
    }

    public function test_one_day_does_not_send_when_only_the_hour_step_is_on_and_one_hour_is_not_sent_late(): void
    {
        $this->enable('1h');
        $this->order(25 * 60);

        $this->tick();

        $this->assertSame(0, OrderFollowUp::count());
    }

    public function test_orders_older_than_three_days_are_left_alone(): void
    {
        $this->enable('1d');
        $this->order(73 * 60);
        $recent = $this->order(71 * 60);

        $this->tick();

        $this->assertSame([$recent->id], OrderFollowUp::pluck('order_id')->unique()->values()->all());
    }

    public function test_orders_from_before_the_feature_went_live_are_ignored(): void
    {
        $this->enable('1h');
        AppSetting::put(FollowUpSettings::LIVE_SINCE, now()->subMinutes(30)->toIso8601String());
        $this->order(90);

        $this->tick();

        $this->assertSame(0, OrderFollowUp::count());
    }

    public function test_nothing_is_sent_when_the_feature_was_never_installed(): void
    {
        $this->enable('1h');
        AppSetting::put(FollowUpSettings::LIVE_SINCE, null);
        $this->order(90);

        $this->assertSame(0, $this->tick());
    }

    public function test_only_the_newest_order_per_buyer_and_class_is_followed_up(): void
    {
        $this->enable('1h');
        $student = Student::create(['name' => 'Siti Aminah', 'email' => 'siti@example.test', 'whatsapp' => '081200000001']);
        $old = $this->order(180, student: $student);
        $new = $this->order(70, student: $student);

        $this->tick();

        $this->assertSame(0, $old->followUps()->count());
        $this->assertSame(2, $new->followUps()->count());
    }

    public function test_paid_buyers_and_buyers_who_got_access_are_skipped(): void
    {
        $this->enable('1h');
        $paid = $this->order(70, ['status' => OrderStatus::Paid, 'paid_at' => now()]);
        $granted = $this->order(70);
        Enrollment::create(['student_id' => $granted->student_id, 'course_id' => $this->course->id, 'source' => 'doku', 'granted_at' => now()]);

        $this->tick();

        $this->assertSame(0, OrderFollowUp::count());
    }

    public function test_an_order_paid_between_selection_and_sending_is_not_messaged(): void
    {
        $this->enable('1h');
        $order = $this->order(70);
        $service = app(UnpaidFollowUps::class);

        $due = $service->due();
        $this->assertCount(1, $due);

        // The payment lands after the list was made.
        $order->update(['status' => OrderStatus::Paid, 'paid_at' => now()]);
        Enrollment::create(['student_id' => $order->student_id, 'course_id' => $this->course->id, 'source' => 'doku', 'granted_at' => now()]);

        $this->assertSame(0, $service->run());
        $this->assertSame(0, OrderFollowUp::count());
    }

    public function test_one_day_step_offers_the_voucher_with_its_real_expiry(): void
    {
        $this->enable('1d');
        $voucher = $this->voucher(['ends_at' => now()->addDays(2)]);
        FollowUpSettings::setVoucherId('1d', $voucher->id);
        $order = $this->order(25 * 60);

        $this->tick();

        $this->assertSame($voucher->id, $order->followUps()->where('channel', 'email')->value('voucher_id'));
        Mail::assertSent(UnpaidOrderFollowUpMail::class, function (UnpaidOrderFollowUpMail $mail) {
            $html = $mail->render();

            return str_contains($html, 'BALIK25')
                && str_contains($html, 'Rp25.000')
                && str_contains($html, 'Rp74.000')
                && str_contains($html, '12 Desember 2026, 17:00 WIB')
                && str_contains($html, 'Desember 2026')
                && str_contains($html, 'voucher=BALIK25')
                && str_contains($html, 'utm_campaign=unpaid_1d')
                && str_contains($html, 'utm_medium=email');
        });
        Http::assertSent(function (Request $request) {
            $params = collect($request['template']['components'][0]['parameters'])->pluck('text')->all();

            return $request['template']['name'] === 'academy_pesanan_1hari_voucher'
                && $params[2] === 'BALIK25'
                && $params[3] === 'Rp25.000'
                && $params[4] === 'Rp74.000'
                && str_starts_with($params[5], 'sampai ')
                && str_contains($params[6], 'voucher=BALIK25');
        });
    }

    public function test_a_voucher_without_an_end_date_states_no_deadline(): void
    {
        $this->enable('1d', whatsapp: false);
        FollowUpSettings::setVoucherId('1d', $this->voucher()->id);
        $order = $this->order(25 * 60);

        $this->tick();

        Mail::assertSent(UnpaidOrderFollowUpMail::class, function (UnpaidOrderFollowUpMail $mail) {
            $html = $mail->render();

            return str_contains($html, 'BALIK25') && ! str_contains($html, 'Kode berlaku sampai');
        });
        $this->assertSame(1, $order->followUps()->count());
    }

    public function test_a_voucher_that_no_longer_holds_is_left_out_of_the_message(): void
    {
        $this->enable('1d');
        FollowUpSettings::setVoucherId('1d', $this->voucher(['ends_at' => now()->subHour()])->id);
        $order = $this->order(25 * 60);

        $this->tick();

        $this->assertNull($order->followUps()->value('voucher_id'));
        Mail::assertSent(UnpaidOrderFollowUpMail::class, fn (UnpaidOrderFollowUpMail $m) => ! str_contains($m->render(), 'BALIK25'));
        Http::assertSent(fn (Request $r) => $r['template']['name'] === 'academy_pesanan_1hari');
    }

    public function test_a_soft_whatsapp_failure_is_retried_and_a_final_one_is_not(): void
    {
        $this->enable('1h', email: false);
        $this->kirimdev = [
            Http::response(['error' => ['code' => 'rate_limited', 'message' => 'slow down']], 429),
            Http::response(['data' => ['id' => 'msg-9', 'status' => 'accepted']], 202),
        ];
        $order = $this->order(70);

        $this->tick();
        $row = $order->followUps()->first();
        $this->assertSame('queued', $row->status);
        $this->assertSame(1, $row->attempts);

        Carbon::setTestNow(now()->addMinutes(2));
        $this->tick();

        $row->refresh();
        $this->assertSame('sent', $row->status);
        $this->assertSame('msg-9', $row->external_id);
        $this->assertSame(2, $row->attempts);
    }

    public function test_an_invalid_number_is_recorded_as_skipped_once(): void
    {
        $this->enable('1h', email: false);
        $student = Student::create(['name' => 'Tanpa Nomor', 'email' => 'x@example.test', 'whatsapp' => '123']);
        $order = $this->order(70, student: $student);

        $this->tick();
        $this->tick();

        $this->assertSame(['skipped'], $order->followUps()->pluck('status')->all());
        Http::assertNothingSent();
    }

    public function test_whatsapp_without_kirimdev_sends_nothing_and_records_nothing(): void
    {
        $this->enable('1h', email: false);
        config(['kirimdev.api_key' => null]);
        $this->order(70);

        $this->tick();

        $this->assertSame(0, OrderFollowUp::count());
    }

    public function test_a_queued_retry_is_dropped_once_the_buyer_has_paid(): void
    {
        $this->enable('1h', email: false);
        $this->kirimdev = [Http::response(['error' => ['code' => 'rate_limited', 'message' => 'x']], 429)];
        $order = $this->order(70);
        $this->tick();

        $order->update(['status' => OrderStatus::Paid, 'paid_at' => now()]);
        Carbon::setTestNow(now()->addMinutes(2));
        $this->tick();

        $this->assertSame('skipped', $order->followUps()->value('status'));
    }

    public function test_command_runs_and_dry_run_sends_nothing(): void
    {
        $this->enable('1h');
        $this->order(70);

        $this->artisan('lms:send-unpaid-follow-ups --dry-run')->assertSuccessful();
        $this->assertSame(0, OrderFollowUp::count());

        $this->artisan('lms:send-unpaid-follow-ups')->assertSuccessful();
        $this->assertSame(2, OrderFollowUp::count());
    }

    public function test_resume_link_lands_on_the_same_class_with_utm_and_voucher(): void
    {
        $order = $this->order(70);
        $voucher = $this->voucher();

        $this->assertSame(
            'https://academy.test/checkout/?kelas=kelas-online-ac&voucher=BALIK25&utm_source=followup&utm_medium=email&utm_campaign=unpaid_1h',
            UnpaidFollowUps::resumeUrl($order->load('course'), '1h', 'email', $voucher),
        );
        $this->assertSame(
            'https://academy.test/checkout/?kelas=kelas-online-ac&utm_source=followup&utm_medium=whatsapp&utm_campaign=unpaid_1d',
            UnpaidFollowUps::resumeUrl($order, '1d', 'whatsapp'),
        );
    }

    public function test_email_copy_has_no_em_dash_and_one_hour_mail_has_no_voucher(): void
    {
        $order = $this->order(70);
        $order->load('student', 'course', 'items.course');
        $url = UnpaidFollowUps::resumeUrl($order, '1h', 'email');

        foreach (['1h', '1d'] as $step) {
            $mail = new UnpaidOrderFollowUpMail($order, $step, $url, 99000);
            $html = $mail->render();

            $this->assertStringNotContainsString('—', $html);
            $this->assertStringContainsString('Lanjutkan pembayaran', $html);
            $this->assertStringContainsString('Halo Budi,', $html);
            $this->assertStringContainsString('Kelas AC Mobil', $html);
            $this->assertStringContainsString('Rp99.000', $html);
            $this->assertStringContainsString('wa.me/', $html);
            $this->assertStringNotContainsString('Kode voucher', $html);
        }

        $this->assertStringContainsString('belum selesai dibayar', (new UnpaidOrderFollowUpMail($order, '1h', $url, 99000))->envelope()->subject);
    }

    public function test_recovered_orders_are_those_paid_after_a_sent_follow_up(): void
    {
        $this->enable('1h', whatsapp: false);
        $recovered = $this->order(70);
        $other = $this->order(70);
        $this->tick();

        Carbon::setTestNow(now()->addMinutes(20));
        $recovered->update(['status' => OrderStatus::Paid, 'paid_at' => now()]);

        $this->assertSame([$recovered->id], Order::recoveredByFollowUp()->pluck('id')->all());
        $this->assertNotContains($other->id, Order::recoveredByFollowUp()->pluck('id')->all());
    }
}
