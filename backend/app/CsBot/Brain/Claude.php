<?php

namespace App\CsBot\Brain;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APITimeoutException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\BadRequestException;
use Anthropic\Core\Exceptions\InternalServerException;
use Anthropic\Core\Exceptions\NotFoundException;
use Anthropic\Core\Exceptions\OverloadedException;
use Anthropic\Core\Exceptions\PaymentRequiredException;
use Anthropic\Core\Exceptions\PermissionDeniedException;
use Anthropic\Core\Exceptions\RateLimitException;
use Anthropic\Core\Exceptions\ServiceUnavailableException;
use App\CsBot\Settings;
use App\Services\Ai\StrictSchema;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * The CS bot's own door to the Claude API, with its own key (saved from the desk,
 * else CSBOT_ANTHROPIC_API_KEY), so its cost never mixes with the Academy AI.
 * Tests swap this class for a fake.
 */
class Claude
{
    private ?Client $client = null;

    private string $clientKey = '';

    public function configured(): bool
    {
        return filled(Settings::anthropicKey());
    }

    /**
     * Asks Anthropic whether a key works before it is saved: null when it does, else why not.
     * A network failure is not the key's fault, so it says so instead of rejecting the key.
     */
    public function checkKey(string $key): ?string
    {
        try {
            $response = Http::withHeaders(['x-api-key' => $key, 'anthropic-version' => '2023-06-01'])
                ->timeout(15)->get(rtrim(config('csbot.anthropic.base_url') ?: 'https://api.anthropic.com', '/').'/v1/models', ['limit' => 1]);
        } catch (Throwable) {
            return 'Server bot tidak bisa menghubungi Anthropic untuk memeriksa kunci. Coba lagi sebentar.';
        }

        return match (true) {
            $response->successful() => null,
            in_array($response->status(), [401, 403], true) => 'Kunci ditolak Anthropic: salah, sudah dicabut, atau kedaluwarsa.',
            default => 'Anthropic belum bisa memeriksa kunci (status '.$response->status().'). Coba lagi sebentar.',
        };
    }

    /**
     * One decision as structured data: the answer must match $tool's schema, and
     * the fields it fills in are the decision. Nothing is parsed out of prose.
     *
     * Structured outputs, not a forced tool call: Sonnet 5.5 and Opus 5.5 reject
     * tool_choice "tool" with a 400, and a schema-constrained answer works on every model.
     *
     * @param  list<array<string, mixed>>  $system
     * @param  list<array<string, mixed>>  $messages
     * @param  array<string, mixed>  $tool  name, description, inputSchema
     * @param  'low'|'medium'|'high'  $effort  how hard the model thinks before it answers
     * @return array{input: ?array<string, mixed>, usage: array<string, int>, refused: bool}
     */
    public function decide(array $system, array $messages, array $tool, string $model, int $maxTokens = 1000, string $effort = 'low'): array
    {
        $message = $this->client()->messages->create(
            // Thinking is on by default on the current models and counts against this cap.
            maxTokens: max($maxTokens, 4000),
            messages: $messages,
            model: $model,
            system: [...$system, ['type' => 'text', 'text' => 'Jawab hanya dengan JSON sesuai skema. '.$tool['description']]],
            outputConfig: [
                'effort' => $effort,
                'format' => ['type' => 'json_schema', 'schema' => StrictSchema::of($tool['inputSchema'])],
            ],
        );

        $input = $message->stopReason === 'max_tokens' ? null : StrictSchema::answer($message->content);

        return [
            'input' => $input,
            'usage' => [
                'input_tokens' => (int) $message->usage->inputTokens,
                'output_tokens' => (int) $message->usage->outputTokens,
                'cache_read_tokens' => (int) $message->usage->cacheReadInputTokens,
                'cache_write_tokens' => (int) $message->usage->cacheCreationInputTokens,
            ],
            'refused' => $message->stopReason === 'refusal',
        ];
    }

    private function client(): Client
    {
        $key = Settings::anthropicKey();

        if ($key === '') {
            throw new RuntimeException('Kunci API AI bot sosmed belum diisi.');
        }

        // A worker outlives a key change from the desk, so the client follows the current key.
        if ($this->client === null || $this->clientKey !== $key) {
            $this->clientKey = $key;
            $this->client = null;
        }

        return $this->client ??= new Client(
            apiKey: $key,
            baseUrl: config('csbot.anthropic.base_url') ?: null,
            requestOptions: ['timeout' => 60],
        );
    }

    /**
     * Why a call to the model failed, in words a manager can act on. Shown on the desk, so it
     * names the cause (key, model, quota, timeout) and never the key or the request itself.
     */
    public static function failure(Throwable $e): string
    {
        $because = match (true) {
            $e instanceof AuthenticationException, $e instanceof PermissionDeniedException => 'kunci API AI bot ditolak (salah atau kedaluwarsa); ganti di Sokasistem, Asisten AI > Sosmed > Gaya, model & kunci',
            $e instanceof NotFoundException => 'model yang dipilih tidak tersedia di layanan AI; pilih model lain di Model & batas',
            $e instanceof PaymentRequiredException => 'saldo atau batas belanja layanan AI habis',
            $e instanceof RateLimitException => 'batas pemakaian AI per menit tercapai; coba lagi beberapa menit lagi',
            $e instanceof OverloadedException, $e instanceof ServiceUnavailableException, $e instanceof InternalServerException => 'layanan AI sedang penuh atau bermasalah; coba lagi sebentar',
            $e instanceof APITimeoutException => 'AI terlalu lama menjawab; coba lagi sebentar',
            $e instanceof APIConnectionException => 'server bot tidak bisa menghubungi layanan AI',
            $e instanceof BadRequestException => 'permintaan ke AI ditolak: '.str($e->getMessage())->squish()->limit(160),
            default => 'galat '.class_basename($e),
        };

        return 'AI tidak bisa dipakai: '.$because.'.';
    }
}
