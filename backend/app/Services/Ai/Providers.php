<?php

namespace App\Services\Ai;

/**
 * Picks Claude or GPT. Both take the same system blocks, messages and tool
 * definitions (in the Claude shape) and return a Reply, so the assistants do
 * not care which one answers.
 */
class Providers
{
    public function __construct(private Claude $claude, private OpenAi $openai) {}

    public function get(string $provider): Claude|OpenAi
    {
        return $provider === 'gpt' ? $this->openai : $this->claude;
    }

    public function ready(string $provider): bool
    {
        return $this->get($provider)->configured();
    }

    /** @return list<string> the providers with a key, Claude first */
    public function available(): array
    {
        return array_values(array_filter(array_keys(AiSettings::PROVIDERS), fn (string $p) => $this->ready($p)));
    }

    /** The preferred provider when it has a key, else the other one, else null. */
    public function pick(string $preferred): ?string
    {
        if ($this->ready($preferred)) {
            return $preferred;
        }

        return $this->available()[0] ?? null;
    }
}
