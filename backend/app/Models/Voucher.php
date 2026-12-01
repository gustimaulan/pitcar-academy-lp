<?php

namespace App\Models;

use App\Enums\OrderStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Voucher extends Model
{
    public const FIXED = 'fixed';

    public const PERCENT = 'percent';

    protected $fillable = ['code', 'label', 'type', 'amount', 'max_discount', 'min_subtotal', 'starts_at', 'ends_at', 'quota', 'one_per_email', 'is_active', 'show_at_checkout', 'notes'];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'max_discount' => 'integer',
            'min_subtotal' => 'integer',
            'quota' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'one_per_email' => 'boolean',
            'is_active' => 'boolean',
            'show_at_checkout' => 'boolean',
        ];
    }

    /** Codes are typed by hand: stored uppercase, no spaces, so any casing matches. */
    protected function code(): Attribute
    {
        return Attribute::make(set: fn (string $value) => mb_strtoupper(preg_replace('/\s+/', '', $value)));
    }

    public static function findByCode(string $code): ?self
    {
        $code = mb_strtoupper(preg_replace('/\s+/', '', $code));

        return $code === '' ? null : static::where('code', $code)->first();
    }

    public function courses(): BelongsToMany
    {
        return $this->belongsToMany(Course::class, 'voucher_courses');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /** Paid orders only: an order nobody paid never uses up a voucher. */
    public function paidOrders(): HasMany
    {
        return $this->orders()->where('status', OrderStatus::Paid);
    }

    public function usedCount(): int
    {
        return (int) ($this->paid_orders_count ?? $this->paidOrders()->count());
    }

    public function hasQuotaLeft(): bool
    {
        return $this->quota === null || $this->usedCount() < $this->quota;
    }

    /** Uses left before the quota runs out; null when the voucher has no quota. */
    public function remaining(): ?int
    {
        return $this->quota === null ? null : max(0, $this->quota - $this->usedCount());
    }

    public function appliesToCourse(Course $course): bool
    {
        return ! $this->courses()->exists() || $this->courses()->whereKey($course->id)->exists();
    }

    /** Active, inside its dates, with quota left. Course and basket rules are checked by VoucherService. */
    public function isCurrentlyUsable(): bool
    {
        return $this->is_active
            && ($this->starts_at === null || $this->starts_at->isPast())
            && ($this->ends_at === null || $this->ends_at->isFuture())
            && $this->hasQuotaLeft();
    }

    public function scopeWithUsage(Builder $query): Builder
    {
        return $query->withCount('paidOrders');
    }

    /** The public checkout link, carrying the code. */
    public function checkoutUrl(string $courseSlug): string
    {
        return rtrim((string) config('lms.frontend_url'), '/').'/checkout/?kelas='.rawurlencode($courseSlug).'&voucher='.rawurlencode($this->code);
    }

    /** "Rp25.000" or "20%". */
    public function amountLabel(): string
    {
        return $this->type === self::PERCENT
            ? $this->amount.'%'
            : 'Rp'.number_format($this->amount, 0, ',', '.');
    }
}
