<?php

namespace App\Services\Lms;

use App\Enums\OrderStatus;
use App\Models\Course;
use App\Models\Order;
use App\Models\Voucher;

/**
 * The one set of voucher rules. The checkout preview, order creation and the
 * follow-up messages all ask here, so they can never disagree.
 */
class VoucherService
{
    /**
     * @return array{voucher: Voucher, subtotal: int, discount: int, total: int}
     *
     * @throws VoucherException
     */
    public function quote(string $code, Course $course, int $subtotal, ?string $email = null): array
    {
        $voucher = Voucher::findByCode($code);

        if ($voucher === null || ! $voucher->is_active) {
            throw new VoucherException('voucher_invalid', 'Kode voucher tidak ditemukan. Periksa lagi ejaannya.');
        }

        return $this->quoteFor($voucher, $course, $subtotal, $email);
    }

    /**
     * @return array{voucher: Voucher, subtotal: int, discount: int, total: int}
     *
     * @throws VoucherException
     */
    public function quoteFor(Voucher $voucher, Course $course, int $subtotal, ?string $email = null): array
    {
        if (! $voucher->is_active) {
            throw new VoucherException('voucher_invalid', 'Kode voucher tidak ditemukan. Periksa lagi ejaannya.');
        }

        if ($voucher->starts_at && $voucher->starts_at->isFuture()) {
            throw new VoucherException('voucher_not_started', 'Voucher ini baru bisa dipakai mulai '.self::date($voucher->starts_at).'.');
        }

        if ($voucher->ends_at && $voucher->ends_at->isPast()) {
            throw new VoucherException('voucher_expired', 'Voucher ini sudah berakhir pada '.self::date($voucher->ends_at).'.');
        }

        if (! $voucher->appliesToCourse($course)) {
            throw new VoucherException('voucher_not_for_course', 'Voucher ini tidak berlaku untuk '.$course->title.'.');
        }

        if (! $voucher->hasQuotaLeft()) {
            throw new VoucherException('voucher_used_up', 'Kuota voucher ini sudah habis.');
        }

        if ($voucher->min_subtotal !== null && $subtotal < $voucher->min_subtotal) {
            throw new VoucherException('voucher_min_subtotal', 'Voucher ini berlaku untuk pembelian minimal Rp'.number_format($voucher->min_subtotal, 0, ',', '.').'. Tambah kelas lain ke pesananmu untuk memakainya.');
        }

        if ($email !== null && $email !== '' && $voucher->one_per_email && $this->usedByEmail($voucher, $email)) {
            throw new VoucherException('voucher_already_used', 'Email ini sudah pernah memakai voucher ini. Satu email hanya bisa memakainya sekali.');
        }

        $discount = self::discount($voucher, $subtotal);

        return ['voucher' => $voucher, 'subtotal' => $subtotal, 'discount' => $discount, 'total' => $subtotal - $discount];
    }

    /**
     * Rupiah off a subtotal. A percent voucher is capped by max_discount, and
     * no voucher takes the total below the minimum charge (or, for a basket
     * that is already cheaper than that, gives nothing).
     */
    public static function discount(Voucher $voucher, int $subtotal): int
    {
        $raw = $voucher->type === Voucher::PERCENT
            ? intdiv($subtotal * min($voucher->amount, 100), 100)
            : $voucher->amount;

        if ($voucher->type === Voucher::PERCENT && $voucher->max_discount !== null) {
            $raw = min($raw, $voucher->max_discount);
        }

        $room = max(0, $subtotal - max(1, (int) config('voucher.min_charge')));

        return max(0, min($raw, $room));
    }

    /**
     * The voucher the checkout page shows on its own for a course: active,
     * inside its dates, quota left, set to show at checkout. Newest wins.
     */
    public function featuredFor(Course $course): ?Voucher
    {
        return Voucher::query()
            ->where('is_active', true)
            ->where('show_at_checkout', true)
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->where(fn ($q) => $q->whereDoesntHave('courses')->orWhereHas('courses', fn ($c) => $c->whereKey($course->id)))
            ->withCount('paidOrders')
            ->latest('id')
            ->get()
            ->first(fn (Voucher $v) => $v->hasQuotaLeft());
    }

    private function usedByEmail(Voucher $voucher, string $email): bool
    {
        return Order::where('voucher_id', $voucher->id)
            ->where('status', OrderStatus::Paid)
            ->whereHas('student', fn ($q) => $q->where('email', mb_strtolower(trim($email))))
            ->exists();
    }

    private static function date($moment): string
    {
        return $moment->timezone(config('app.display_timezone'))->locale('id')->translatedFormat('j F Y, H:i').' WIB';
    }
}
