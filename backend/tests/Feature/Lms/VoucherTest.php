<?php

namespace Tests\Feature\Lms;

use App\Enums\OrderStatus;
use App\Models\Course;
use App\Models\Order;
use App\Models\Student;
use App\Models\Voucher;
use App\Services\Doku\DokuCheckout;
use App\Services\Lms\VoucherService;
use Database\Seeders\LmsCourseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class VoucherTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'doku.client_id' => 'BRN-0000-TEST',
            'doku.secret_key' => 'SK-test-secret',
            'doku.base_url' => 'https://api-sandbox.doku.com',
            'app.url' => 'https://api-academy.test',
            'kirimdev.api_key' => null,
            'voucher.min_charge' => 10000,
            'lms.frontend_url' => 'https://academy.test',
        ]);

        Mail::fake();
        $this->seed(LmsCourseSeeder::class);
    }

    private function voucher(array $over = []): Voucher
    {
        return Voucher::create($over + ['code' => 'HEMAT25', 'label' => 'Diskon pembeli baru', 'type' => 'fixed', 'amount' => 25000]);
    }

    private function preview(array $over = [])
    {
        return $this->postJson('/api/checkout/voucher', $over + ['code' => 'hemat25', 'course' => 'kelas-online-ac']);
    }

    private function fakeDoku(): void
    {
        Http::fake(['api-sandbox.doku.com/checkout/v1/payment' => Http::response(['response' => ['payment' => [
            'url' => 'https://sandbox.doku.com/checkout-link-v2/abc', 'token_id' => 'abc',
            'expired_date' => now('Asia/Jakarta')->addHour()->format('YmdHis'),
        ]]])]);
    }

    private function buyer(array $over = []): array
    {
        return $over + ['course' => 'kelas-online-ac', 'name' => 'Budi Santoso', 'email' => 'budi@example.test', 'whatsapp' => '081234567890'];
    }

    private function paidOrder(Voucher $voucher, string $email = 'lain@example.test'): Order
    {
        $student = Student::firstOrCreate(['email' => $email], ['name' => 'Lain', 'whatsapp' => '6281200000000']);

        return Order::create([
            'number' => 'PA'.uniqid(), 'student_id' => $student->id, 'course_id' => Course::where('slug', 'kelas-online-ac')->value('id'),
            'amount' => 74000, 'subtotal' => 99000, 'discount' => 25000, 'voucher_id' => $voucher->id, 'voucher_code' => $voucher->code,
            'status' => OrderStatus::Paid, 'gateway' => 'doku', 'paid_at' => now(),
        ]);
    }

    public function test_preview_returns_the_discount_case_insensitively(): void
    {
        $this->voucher(['ends_at' => now()->addDays(3)]);

        $this->preview()->assertOk()->assertJson([
            'code' => 'HEMAT25', 'label' => 'Diskon pembeli baru', 'type' => 'fixed', 'amount' => 25000,
            'discount' => 25000, 'subtotal' => 99000, 'total' => 74000,
        ])->assertJsonPath('ends_at', fn ($v) => is_string($v));
    }

    public function test_preview_counts_the_addon_in_the_subtotal(): void
    {
        $this->voucher();

        $this->preview(['addons' => ['kelas-online-inspeksi']])->assertOk()->assertJson(['subtotal' => 178000, 'total' => 153000]);
    }

    public function test_each_rejection_has_its_own_code_and_a_specific_message(): void
    {
        $this->preview(['code' => 'NOPE'])->assertStatus(422)->assertJsonPath('code', 'voucher_invalid');

        $this->voucher(['code' => 'OFF', 'is_active' => false]);
        $this->preview(['code' => 'off'])->assertStatus(422)->assertJsonPath('code', 'voucher_invalid');

        $this->voucher(['code' => 'SOON', 'starts_at' => now()->addDay()]);
        $this->preview(['code' => 'SOON'])->assertStatus(422)->assertJsonPath('code', 'voucher_not_started');

        $this->voucher(['code' => 'OLD', 'ends_at' => now()->subDay()]);
        $this->preview(['code' => 'OLD'])->assertStatus(422)->assertJsonPath('code', 'voucher_expired')
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'sudah berakhir'));

        $scoped = $this->voucher(['code' => 'INSPEKSI']);
        $scoped->courses()->attach(Course::where('slug', 'kelas-online-inspeksi')->value('id'));
        $this->preview(['code' => 'INSPEKSI'])->assertStatus(422)->assertJsonPath('code', 'voucher_not_for_course');
        $this->preview(['code' => 'INSPEKSI', 'course' => 'kelas-online-inspeksi'])->assertOk();

        $this->voucher(['code' => 'BESAR', 'min_subtotal' => 150000]);
        $this->preview(['code' => 'BESAR'])->assertStatus(422)->assertJsonPath('code', 'voucher_min_subtotal')
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'Rp150.000'));
        $this->preview(['code' => 'BESAR', 'addons' => ['kelas-online-inspeksi']])->assertOk();

        $full = $this->voucher(['code' => 'TERBATAS', 'quota' => 1]);
        $this->paidOrder($full);
        $this->preview(['code' => 'TERBATAS'])->assertStatus(422)->assertJsonPath('code', 'voucher_used_up');

        $once = $this->voucher(['code' => 'SEKALI']);
        $this->paidOrder($once, 'budi@example.test');
        $this->preview(['code' => 'SEKALI', 'email' => 'Budi@Example.test'])->assertStatus(422)->assertJsonPath('code', 'voucher_already_used');
        $this->preview(['code' => 'SEKALI', 'email' => 'baru@example.test'])->assertOk();
        $this->preview(['code' => 'SEKALI'])->assertOk();
    }

    public function test_unpaid_orders_do_not_use_up_the_quota(): void
    {
        $voucher = $this->voucher(['quota' => 1]);
        $paid = $this->paidOrder($voucher);
        $paid->update(['status' => OrderStatus::Pending]);

        $this->assertSame(0, $voucher->paidOrders()->count());
        $this->preview()->assertOk();
    }

    public function test_discount_math(): void
    {
        $fixed = new Voucher(['type' => 'fixed', 'amount' => 25000]);
        $this->assertSame(25000, VoucherService::discount($fixed, 99000));

        $percent = new Voucher(['type' => 'percent', 'amount' => 20]);
        $this->assertSame(19800, VoucherService::discount($percent, 99000));

        $capped = new Voucher(['type' => 'percent', 'amount' => 50, 'max_discount' => 30000]);
        $this->assertSame(30000, VoucherService::discount($capped, 99000));
        $this->assertSame(10000, VoucherService::discount($capped, 20000));

        // Never below the minimum charge.
        $big = new Voucher(['type' => 'fixed', 'amount' => 500000]);
        $this->assertSame(89000, VoucherService::discount($big, 99000));
        $all = new Voucher(['type' => 'percent', 'amount' => 100]);
        $this->assertSame(89000, VoucherService::discount($all, 99000));

        // A basket already under the floor gets nothing.
        $this->assertSame(0, VoucherService::discount($fixed, 8000));
    }

    public function test_order_creation_applies_the_voucher_and_sends_the_discounted_amount_to_doku(): void
    {
        $this->fakeDoku();
        $voucher = $this->voucher();

        $response = $this->postJson('/api/checkout', $this->buyer(['voucher' => 'hemat25']))
            ->assertCreated()
            ->assertJson(['amount' => 74000, 'subtotal' => 99000, 'discount' => 25000, 'voucher_code' => 'HEMAT25']);

        $order = Order::where('number', $response->json('order'))->firstOrFail();
        $this->assertSame($voucher->id, $order->voucher_id);
        $this->assertSame(74000, $order->amount);

        Http::assertSent(function (Request $request) {
            $lines = collect($request['order']['line_items']);

            return $request['order']['amount'] === 74000 && $lines->sum('price') === 74000 && $lines->every(fn ($l) => $l['price'] >= 1);
        });

        $this->getJson('/api/checkout/orders/'.$order->number)->assertJson(['amount' => 74000, 'subtotal' => 99000, 'discount' => 25000, 'voucher_code' => 'HEMAT25']);
    }

    public function test_bundle_discount_keeps_doku_line_items_adding_up(): void
    {
        $this->fakeDoku();
        $this->voucher(['type' => 'percent', 'amount' => 33]);

        $this->postJson('/api/checkout', $this->buyer(['voucher' => 'HEMAT25', 'addons' => ['kelas-online-inspeksi']]))->assertCreated();

        Http::assertSent(function (Request $request) {
            $lines = collect($request['order']['line_items']);

            return $lines->count() === 2 && $lines->sum('price') === $request['order']['amount'] && $request['order']['amount'] === 178000 - intdiv(178000 * 33, 100);
        });
    }

    public function test_an_order_without_a_voucher_is_unchanged(): void
    {
        $this->fakeDoku();

        $this->postJson('/api/checkout', $this->buyer())
            ->assertCreated()
            ->assertJson(['amount' => 99000, 'subtotal' => 99000, 'discount' => 0, 'voucher_code' => null]);
    }

    public function test_a_voucher_that_stopped_holding_is_refused_not_dropped(): void
    {
        $this->fakeDoku();
        $this->voucher(['ends_at' => now()->subMinute()]);

        $this->postJson('/api/checkout', $this->buyer(['voucher' => 'HEMAT25']))
            ->assertStatus(422)
            ->assertJsonPath('code', 'voucher_expired');

        $this->assertSame(0, Order::count());
        Http::assertNothingSent();
    }

    public function test_one_per_email_is_enforced_at_submit(): void
    {
        $this->fakeDoku();
        $voucher = $this->voucher();
        $this->paidOrder($voucher, 'budi@example.test');

        $this->postJson('/api/checkout', $this->buyer(['voucher' => 'HEMAT25']))
            ->assertStatus(422)->assertJsonPath('code', 'voucher_already_used');
    }

    public function test_resubmitting_with_a_different_voucher_makes_a_new_invoice(): void
    {
        $this->fakeDoku();
        $this->voucher();

        $first = $this->postJson('/api/checkout', $this->buyer())->assertCreated();
        $second = $this->postJson('/api/checkout', $this->buyer(['voucher' => 'HEMAT25', 'order' => $first->json('order'), 'claim' => $first->json('claim')]))->assertCreated();

        $this->assertNotSame($first->json('order'), $second->json('order'));
        $this->assertSame(74000, $second->json('amount'));
    }

    public function test_other_throttled_calls_do_not_use_up_voucher_checks(): void
    {
        $this->voucher();

        // A buyer polling the course and purchase feed spends the shared per-IP counter.
        for ($i = 0; $i < 25; $i++) {
            $this->getJson('/api/checkout/courses/kelas-online-ac')->assertOk();
        }

        $this->preview()->assertOk();
    }

    public function test_payloads_carry_remaining_quota_for_the_deadline_line(): void
    {
        $limited = $this->voucher(['quota' => 5, 'show_at_checkout' => true, 'ends_at' => now()->addDay()]);
        $this->paidOrder($limited);

        $this->getJson('/api/checkout/courses/kelas-online-ac')
            ->assertJsonPath('featured_voucher.remaining', 4)
            ->assertJsonPath('featured_voucher.ends_at', $limited->ends_at->toIso8601String());
        $this->preview()->assertOk()->assertJsonPath('remaining', 4);

        $limited->update(['quota' => null]);
        $this->preview()->assertOk()->assertJsonPath('remaining', null);
    }

    public function test_featured_voucher_is_in_the_course_payload(): void
    {
        $this->getJson('/api/checkout/courses/kelas-online-ac')->assertJsonPath('featured_voucher', null);

        $this->voucher(['code' => 'LAMA', 'show_at_checkout' => true]);
        $this->voucher(['code' => 'BARU', 'show_at_checkout' => true, 'type' => 'percent', 'amount' => 20, 'max_discount' => 30000, 'ends_at' => now()->addWeek()]);
        $this->voucher(['code' => 'TERSEMBUNYI', 'show_at_checkout' => false]);

        $this->getJson('/api/checkout/courses/kelas-online-ac')
            ->assertJsonPath('featured_voucher.code', 'BARU')
            ->assertJsonPath('featured_voucher.type', 'percent')
            ->assertJsonPath('featured_voucher.amount', 20)
            ->assertJsonPath('featured_voucher.max_discount', 30000)
            ->assertJsonStructure(['featured_voucher' => ['code', 'label', 'type', 'amount', 'max_discount', 'ends_at']]);
    }

    public function test_featured_voucher_skips_ones_that_do_not_apply(): void
    {
        $this->voucher(['code' => 'MATI', 'show_at_checkout' => true, 'is_active' => false]);
        $this->voucher(['code' => 'USAI', 'show_at_checkout' => true, 'ends_at' => now()->subDay()]);
        $this->voucher(['code' => 'BELUM', 'show_at_checkout' => true, 'starts_at' => now()->addDay()]);
        $this->paidOrder($this->voucher(['code' => 'HABIS', 'show_at_checkout' => true, 'quota' => 1]));
        $other = $this->voucher(['code' => 'LAIN', 'show_at_checkout' => true]);
        $other->courses()->attach(Course::where('slug', 'kelas-online-inspeksi')->value('id'));

        $this->getJson('/api/checkout/courses/kelas-online-ac')->assertJsonPath('featured_voucher', null);
        $this->getJson('/api/checkout/courses/kelas-online-inspeksi')->assertJsonPath('featured_voucher.code', 'LAIN');
    }

    public function test_doku_line_prices_always_add_up_to_the_charge(): void
    {
        foreach ([[99000, 79000], [99000], [1, 1, 1]] as $prices) {
            foreach ([10000, 1500, 3] as $charged) {
                $out = DokuCheckout::chargedPrices($prices, min($charged, array_sum($prices)));
                $this->assertSame(min($charged, array_sum($prices)), array_sum($out));
                $this->assertCount(count($prices), $out);
            }
        }
    }
}
