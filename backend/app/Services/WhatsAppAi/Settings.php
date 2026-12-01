<?php

namespace App\Services\WhatsAppAi;

use App\Models\AppSetting;

/**
 * The knobs of the WhatsApp AI. A value saved in the panel (app_settings)
 * wins; otherwise the config default (which comes from .env) applies.
 */
class Settings
{
    public const KEYS = [
        'enabled', 'handoff_label', 'handoff_message', 'business_hours_note', 'payment_note',
        'debounce_seconds', 'human_silence_hours', 'max_replies_per_day', 'max_replies_per_number_per_hour',
    ];

    public const DEFAULT_HANDOFF_MESSAGE = 'Terima kasih, pesanmu sudah kami teruskan ke tim Pitcar Academy. Salah satu dari tim akan membalas di chat ini secepatnya.';

    public static function enabled(): bool
    {
        $saved = AppSetting::get('wa_ai.enabled');

        return $saved === null ? (bool) config('kirimdev.ai.enabled') : $saved === '1';
    }

    public static function handoffLabel(): string
    {
        return trim((string) (self::text('handoff_label') ?? config('kirimdev.ai.handoff_label'))) ?: 'butuh-cs';
    }

    public static function handoffMessage(): string
    {
        $message = trim((string) (self::text('handoff_message') ?? '')) ?: self::DEFAULT_HANDOFF_MESSAGE;
        $hours = self::businessHoursNote();

        return $hours === '' ? $message : $message.' '.$hours;
    }

    /** E.g. "Tim kami membalas Senin sampai Sabtu, 08.00 sampai 17.00 WIB." Empty = no note. */
    public static function businessHoursNote(): string
    {
        return trim((string) self::text('business_hours_note'));
    }

    /** Overrides the payment methods text derived from the DOKU config. Empty = derive. */
    public static function paymentNote(): string
    {
        return trim((string) self::text('payment_note'));
    }

    public static function debounceSeconds(): int
    {
        return self::int('debounce_seconds', (int) config('kirimdev.ai.debounce_seconds'), 0, 300);
    }

    public static function humanSilenceHours(): int
    {
        return self::int('human_silence_hours', (int) config('kirimdev.ai.human_silence_hours'), 0, 168);
    }

    public static function maxRepliesPerDay(): int
    {
        return self::int('max_replies_per_day', (int) config('kirimdev.ai.max_replies_per_day'), 0, 100000);
    }

    public static function maxRepliesPerNumberPerHour(): int
    {
        return self::int('max_replies_per_number_per_hour', (int) config('kirimdev.ai.max_replies_per_number_per_hour'), 0, 1000);
    }

    public static function model(): ?string
    {
        return filled(config('kirimdev.ai.model')) ? (string) config('kirimdev.ai.model') : null;
    }

    public static function put(string $key, string|int|bool|null $value): void
    {
        AppSetting::put('wa_ai.'.$key, is_bool($value) ? ($value ? '1' : '0') : ($value === null ? null : (string) $value));
    }

    private static function text(string $key): ?string
    {
        $value = AppSetting::get('wa_ai.'.$key);

        return $value === null || trim($value) === '' ? null : $value;
    }

    private static function int(string $key, int $default, int $min, int $max): int
    {
        $saved = self::text($key);

        return max($min, min($max, $saved === null ? $default : (int) $saved));
    }
}
