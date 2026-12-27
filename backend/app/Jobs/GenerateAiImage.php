<?php

namespace App\Jobs;

use App\Models\AiImage;
use App\Services\Ai\OpenAi;
use App\Services\Ai\Posters;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** The image model takes up to a few minutes, longer than a page request. */
class GenerateAiImage implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public int $imageId) {}

    public function handle(OpenAi $openai): void
    {
        $image = AiImage::find($this->imageId);

        if ($image?->waiting()) {
            Posters::generate($image, $openai);
        }
    }

    public function failed(?\Throwable $e): void
    {
        AiImage::whereKey($this->imageId)->whereIn('status', [AiImage::QUEUED, AiImage::RUNNING])
            ->update(['status' => AiImage::FAILED, 'error' => 'Waktu habis saat membuat poster.']);
    }
}
