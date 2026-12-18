<?php

namespace App\CsBot\Brain;

use Anthropic\Client;
use Anthropic\Messages\ToolUseBlock;
use RuntimeException;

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
     * One decision as structured data: Claude must call $tool, and the
     * arguments it fills in are the decision. Nothing is parsed out of prose.
     *
     * @param  list<array<string, mixed>>  $system
     * @param  list<array<string, mixed>>  $messages
     * @param  array<string, mixed>  $tool  name, description, inputSchema
     * @return array{input: ?array<string, mixed>, usage: array<string, int>, refused: bool}
     */
    public function decide(array $system, array $messages, array $tool, string $model, int $maxTokens = 1000): array
    {
        $message = $this->client()->messages->create(
            maxTokens: $maxTokens,
            messages: $messages,
            model: $model,
            system: $system,
            tools: [$tool],
            toolChoice: ['type' => 'tool', 'name' => $tool['name']],
        );

        $input = null;

        foreach ($message->content as $block) {
            if ($block instanceof ToolUseBlock && $block->name === $tool['name']) {
                $input = json_decode((string) json_encode($block->input), true);
                $input = is_array($input) ? $input : null;
                break;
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
}
