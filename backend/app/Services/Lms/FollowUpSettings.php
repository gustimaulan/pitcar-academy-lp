<?php

namespace App\Services\Lms;

use App\Models\AppSetting;
use App\Models\OrderFollowUp;
use Carbon\CarbonImmutable;

/**
 * The admin's choices for the unpaid-order follow-ups, kept in app_settings.
 * Everything is off until the admin switches it on.
 */
class FollowUpSettings
{
    public const LIVE_SINCE = 'followup.live_since';

    public static function enabled(string $step, string $channel): bool
    {
        return AppSetting::get("followup.{$step}.{$channel}") === '1';
    }

    public static function setEnabled(string $step, string $channel, bool $on): void
    {
        AppSetting::put("followup.{$step}.{$channel}", $on ? '1' : '0');
    }

    public static function anyEnabled(): bool
    {
        foreach (OrderFollowUp::STEPS as $step) {
            foreach (OrderFollowUp::CHANNELS as $channel) {
                if (self::enabled($step, $channel)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return list<string> */
    public static function channels(string $step): array
    {
        return array_values(array_filter(OrderFollowUp::CHANNELS, fn (string $c) => self::enabled($step, $c)));
    }

    public static function voucherId(string $step): ?int
    {
        $id = AppSetting::get("followup.{$step}.voucher_id");

        return filled($id) ? (int) $id : null;
    }

    public static function setVoucherId(string $step, ?int $id): void
    {
        AppSetting::put("followup.{$step}.voucher_id", $id === null ? null : (string) $id);
    }

    /** The WhatsApp template for a step; the 1d step has one with a voucher and one without. */
    public static function template(string $step, bool $withVoucher = false): string
    {
        $variant = $step === OrderFollowUp::STEP_1D && $withVoucher;

        return AppSetting::get(self::templateKey($step, $variant)) ?: (string) config('followup.templates.'.($variant ? '1d_voucher' : $step));
    }

    public static function setTemplate(string $step, bool $withVoucher, ?string $name): void
    {
        AppSetting::put(self::templateKey($step, $step === OrderFollowUp::STEP_1D && $withVoucher), filled($name) ? trim($name) : null);
    }

    private static function templateKey(string $step, bool $variant): string
    {
        return "followup.{$step}.template".($variant ? '_voucher' : '');
    }

    /** Orders placed before this are never followed up. Null means the feature was never installed: send nothing. */
    public static function liveSince(): ?CarbonImmutable
    {
        $value = AppSetting::get(self::LIVE_SINCE);

        return filled($value) ? CarbonImmutable::parse($value) : null;
    }

    public static function resetLiveSince(): void
    {
        AppSetting::put(self::LIVE_SINCE, now()->toIso8601String());
    }
}
