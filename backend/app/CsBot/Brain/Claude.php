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
use Anthropic\Messages\TextBlock;
use RuntimeException;
use Throwable;

/**
 * The CS bot's own door to the Claude API, with its own key
 * (CSBOT_ANTHROPIC_API_KEY), so its cost never mixes with the Academy AI.
 * Tests swap this class for a fake.
 */
class Claude
{
    private ?Client $client = null;

    public function configured(): bool
    {
        return filled(config('csbot.anthropic.key'));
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
                'format' => ['type' => 'json_schema', 'schema' => self::strict($tool['inputSchema'])],
            ],
        );

        $input = null;

        if ($message->stopReason !== 'max_tokens') {
            foreach ($message->content as $block) {
                if ($block instanceof TextBlock) {
                    $input = json_decode($block->text, true);
                    $input = is_array($input) ? $input : null;
                    break;
                }
            }
        }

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

    /**
     * A tool schema made fit for structured outputs: every object closed with
     * additionalProperties false, and the number and length limits the API does not take removed.
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    public static function strict(array $schema): array
    {
        unset($schema['minimum'], $schema['maximum'], $schema['exclusiveMinimum'], $schema['exclusiveMaximum'], $schema['multipleOf'], $schema['minLength'], $schema['maxLength']);

        if (($schema['type'] ?? null) === 'object' || isset($schema['properties'])) {
            $schema['additionalProperties'] = false;
        }

        if (is_array($schema['properties'] ?? null)) {
            $schema['properties'] = array_map(fn ($property) => is_array($property) ? self::strict($property) : $property, $schema['properties']);
        }

        if (is_array($schema['items'] ?? null)) {
            $schema['items'] = self::strict($schema['items']);
        }

        return $schema;
    }

    private function client(): Client
    {
        if (! $this->configured()) {
            throw new RuntimeException('CSBOT_ANTHROPIC_API_KEY belum diisi.');
        }

        return $this->client ??= new Client(
            apiKey: (string) config('csbot.anthropic.key'),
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
            $e instanceof AuthenticationException, $e instanceof PermissionDeniedException => 'kunci API AI di server bot ditolak',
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
