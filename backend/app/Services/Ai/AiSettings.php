<?php

namespace App\Services\Ai;

use App\Models\AppSetting;

/**
 * Which AI answers where, saved in app_settings so a change needs no deploy.
 * The Claude key stays in .env; the OpenAI key can be saved from the admin
 * (encrypted) or come from .env.
 */
final class AiSettings
{
    public const PROVIDERS = ['claude' => 'Claude', 'gpt' => 'GPT'];

    public const IMAGE_QUALITIES = ['low' => 'Rendah (paling murah)', 'medium' => 'Sedang', 'high' => 'Tinggi (paling mahal)'];

    public static function openaiKey(): string
    {
        return (string) (AppSetting::secret('ai.openai_key') ?: config('services.openai.key'));
    }

    public static function openaiKeySaved(): bool
    {
        return filled(AppSetting::secret('ai.openai_key'));
    }

    public static function openaiModel(): string
    {
        return trim((string) (AppSetting::get('ai.openai_model') ?: config('services.openai.model')));
    }

    public static function claudeModel(): string
    {
        return (string) config('services.anthropic.model');
    }

    /** The provider the class tutor uses; the team's assistant is chosen per question. */
    public static function studentProvider(): string
    {
        return self::valid(AppSetting::get('ai.student_provider'));
    }

    public static function adminProvider(): string
    {
        return self::valid(AppSetting::get('ai.admin_provider'));
    }

    public static function studentMotionLimit(): int
    {
        return max(0, (int) (AppSetting::get('ai.student_motion_limit') ?? config('services.openai.student_motion_limit', 5)));
    }

    public static function imageModel(): string
    {
        return trim((string) (AppSetting::get('ai.image_model') ?: config('services.openai.image_model')));
    }

    public static function imageQuality(): string
    {
        $quality = (string) AppSetting::get('ai.image_quality');

        return array_key_exists($quality, self::IMAGE_QUALITIES) ? $quality : 'medium';
    }

    /** Posters per team member per day; 0 means no limit. */
    public static function imageDailyLimit(): int
    {
        return max(0, (int) (AppSetting::get('ai.image_daily_limit') ?? 20));
    }

    /** Posters need the OpenAI key and an image model, whichever AI writes the answer. */
    public static function imageReady(): bool
    {
        return self::openaiKey() !== '' && self::imageModel() !== '';
    }

    public static function label(?string $provider): string
    {
        return self::PROVIDERS[$provider] ?? 'Claude';
    }

    public static function model(string $provider): string
    {
        return $provider === 'gpt' ? self::openaiModel() : self::claudeModel();
    }

    private static function valid(?string $provider): string
    {
        return array_key_exists((string) $provider, self::PROVIDERS) ? (string) $provider : 'claude';
    }
}
