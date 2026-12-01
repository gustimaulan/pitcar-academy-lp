<?php

namespace Tests\Feature\Lms;

use App\Enums\CourseStatus;
use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Filament\Pages\UnpaidFollowUpSettings;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\Vouchers\Pages\CreateVoucher;
use App\Filament\Resources\Vouchers\Pages\ListVouchers;
use App\Filament\Resources\Vouchers\VoucherResource;
use App\Models\Course;
use App\Models\Order;
use App\Models\OrderFollowUp;
use App\Models\Student;
use App\Models\User;
use App\Models\Voucher;
use App\Services\Lms\FollowUpSettings;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class VoucherPanelTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): void
    {
        Filament::setCurrentPanel('admin');
        $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));
    }

    public function test_only_admins_see_vouchers(): void
    {
        Filament::setCurrentPanel('admin');
        $this->actingAs(User::factory()->create(['role' => UserRole::Manager]));

        $this->assertFalse(VoucherResource::canViewAny());
    }

    public function test_admin_creates_a_voucher_and_the_list_shows_it_with_usage_and_link(): void
    {
        $this->admin();
        $course = Course::create(['slug' => 'kelas-online-ac', 'title' => 'Kelas AC', 'price' => 99000, 'status' => CourseStatus::Published]);

        Livewire::test(CreateVoucher::class)
            ->fillForm(['code' => 'hemat10', 'label' => 'Diskon', 'type' => 'percent', 'amount' => 10, 'is_active' => true])
            ->call('create')
            ->assertHasNoFormErrors();

        $voucher = Voucher::firstOrFail();
        $this->assertSame('HEMAT10', $voucher->code);

        Livewire::test(ListVouchers::class)
            ->assertCanSeeTableRecords([$voucher])
            ->assertTableColumnStateSet('link', 'https://academy.pitcar.co.id/checkout/?kelas=kelas-online-ac&voucher=HEMAT10', $voucher)
            ->assertTableColumnStateSet('paid_orders_count', 0, $voucher);
    }

    public function test_percent_over_100_is_rejected(): void
    {
        $this->admin();

        Livewire::test(CreateVoucher::class)
            ->fillForm(['code' => 'GILA', 'label' => 'x', 'type' => 'percent', 'amount' => 150])
            ->call('create')
            ->assertHasFormErrors(['amount']);
    }

    public function test_follow_up_settings_save_and_going_live_resets_the_cutoff(): void
    {
        $this->admin();
        $voucher = Voucher::create(['code' => 'BALIK', 'label' => 'x', 'type' => 'fixed', 'amount' => 1000]);

        Livewire::test(UnpaidFollowUpSettings::class)
            ->fillForm(['1h_email' => true, '1d_email' => true, '1d_whatsapp' => true, '1d_voucher' => $voucher->id, '1d_template' => 'tpl_plain', '1d_template_voucher' => 'tpl_v'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertTrue(FollowUpSettings::enabled('1h', 'email'));
        $this->assertFalse(FollowUpSettings::enabled('1h', 'whatsapp'));
        $this->assertSame($voucher->id, FollowUpSettings::voucherId('1d'));
        $this->assertNull(FollowUpSettings::voucherId('1h'));
        $this->assertSame('tpl_plain', FollowUpSettings::template('1d'));
        $this->assertSame('tpl_v', FollowUpSettings::template('1d', true));
        $this->assertSame('academy_pesanan_1jam', FollowUpSettings::template('1h'));
        $this->assertTrue(FollowUpSettings::liveSince()->diffInSeconds(now(), true) < 5);
    }

    public function test_orders_list_shows_discount_and_follow_up_status(): void
    {
        $this->admin();
        $course = Course::create(['slug' => 'kelas-online-ac', 'title' => 'Kelas AC', 'price' => 99000, 'status' => CourseStatus::Published]);
        $student = Student::create(['name' => 'Budi', 'email' => 'b@example.test', 'whatsapp' => '6281234567890']);
        $order = Order::create([
            'number' => 'PA1', 'student_id' => $student->id, 'course_id' => $course->id, 'amount' => 74000, 'subtotal' => 99000,
            'discount' => 25000, 'voucher_code' => 'HEMAT25', 'status' => OrderStatus::Pending, 'gateway' => 'doku',
        ]);
        OrderFollowUp::create(['order_id' => $order->id, 'step' => '1h', 'channel' => 'email', 'status' => 'sent', 'sent_at' => now()]);
        OrderFollowUp::create(['order_id' => $order->id, 'step' => '1h', 'channel' => 'whatsapp', 'status' => 'failed', 'error' => 'template_not_approved']);

        Livewire::test(ListOrders::class)
            ->set('activeTab', 'all')
            ->assertCanSeeTableRecords([$order])
            ->assertSee('voucher HEMAT25')
            ->assertSee('1 jam email: terkirim')
            ->assertSee('1 jam WA: gagal');

        Livewire::test(ListOrders::class)->set('activeTab', 'recovered')->assertCanNotSeeTableRecords([$order]);
    }
}
