<?php

namespace App\Services\Ai;

use App\Models\LessonAttachment;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * GPT through the OpenAI Responses API, with the same methods as Claude so an
 * assistant can use either. It takes Claude-shaped system blocks, messages
 * and tool definitions and converts them here. Nothing is stored at OpenAI
 * (store false); reasoning goes back encrypted between tool rounds.
 */
class OpenAi
{
    public function configured(): bool
    {
        return filled(AiSettings::openaiKey()) && filled(AiSettings::openaiModel());
    }

    /**
     * Streams one answer; $onText receives each piece of text.
     *
     * @param  list<array<string, mixed>>  $system
     * @param  list<array<string, mixed>>  $messages
     * @param  callable(string): void  $onText
     */
    public function stream(array $system, array $messages, callable $onText, string $effort = 'medium'): Reply
    {
        $response = $this->http()->withOptions(['stream' => true])
            ->post('responses', $this->body($system, $messages, $effort) + ['stream' => true]);
        $this->guard($response);

        $reply = new Reply;
        $body = $response->toPsrResponse()->getBody();
        $buffer = '';

        while (! $body->eof()) {
            $buffer .= str_replace("\r\n", "\n", $body->read(8192));
            while (($cut = strpos($buffer, "\n\n")) !== false) {
                $this->event(substr($buffer, 0, $cut), $reply, $onText);
                $buffer = substr($buffer, $cut + 2);
            }
        }
        if (trim($buffer) !== '') {
            $this->event($buffer, $reply, $onText);
        }

        return $reply;
    }

    /**
     * Answers with tools, running each call through $runTool until GPT writes
     * its answer.
     *
     * @param  list<array<string, mixed>>  $system
     * @param  list<array<string, mixed>>  $messages
     * @param  list<array<string, mixed>>  $tools  Claude shape: name, description, inputSchema
     * @param  callable(string, array<string, mixed>): string  $runTool
     */
    public function runTools(array $system, array $messages, array $tools, callable $runTool, int $maxRounds = 8): Reply
    {
        $reply = new Reply;
        $body = $this->body($system, $messages, 'medium');
        $body['tools'] = array_map(fn (array $t) => [
            'type' => 'function',
            'name' => $t['name'],
            'description' => $t['description'],
            'parameters' => self::strict($t['inputSchema']),
            'strict' => true,
        ], $tools);

        for ($round = 0; $round < $maxRounds; $round++) {
            $data = $this->respond($body);
            $this->usage($reply, $data);
            $output = $data['output'] ?? [];
            $calls = array_values(array_filter($output, fn ($o) => ($o['type'] ?? null) === 'function_call'));

            if ($calls === []) {
                $this->finish($reply, $data);

                return $reply;
            }

            array_push($body['input'], ...$output);
            foreach ($calls as $call) {
                $args = json_decode((string) ($call['arguments'] ?? '{}'), true);
                try {
                    $result = $runTool((string) $call['name'], is_array($args) ? $args : []);
                } catch (\Throwable $e) {
                    report($e);
                    $result = 'Error: '.$e->getMessage();
                }
                $body['input'][] = ['type' => 'function_call_output', 'call_id' => $call['call_id'], 'output' => $result];
            }
        }

        throw new RuntimeException('AI tidak selesai menyusun jawaban setelah '.$maxRounds.' langkah.');
    }

    /**
     * One answer as JSON matching $tool's schema. Returns the input, or null
     * when GPT declined or the answer was cut off.
     *
     * @return array{input: ?array<string, mixed>, reply: Reply}
     */
    public function decide(array $system, array $messages, array $tool, ?string $model = null, int $maxTokens = 1500, string $effort = 'low'): array
    {
        $body = $this->body([...$system, ['type' => 'text', 'text' => 'Jawab hanya dengan JSON sesuai skema. '.$tool['description']]], $messages, $effort);
        $body['max_output_tokens'] = max($maxTokens, 4000);
        $body['text'] = ['format' => ['type' => 'json_schema', 'name' => $tool['name'], 'schema' => self::strict($tool['inputSchema']), 'strict' => true]];

        $reply = new Reply;
        $data = $this->respond($body);
        $this->usage($reply, $data);
        $this->finish($reply, $data);

        $input = $reply->refused() || $reply->stopReason === 'max_tokens' ? null : json_decode($reply->text, true);

        return ['input' => is_array($input) ? $input : null, 'reply' => $reply];
    }

    /** A class PDF as an input_file block, uploaded once and remembered. */
    public function documentBlock(LessonAttachment $attachment): ?array
    {
        $id = $this->fileId($attachment);

        return $id ? ['type' => 'input_file', 'file_id' => $id] : null;
    }

    public function fileId(LessonAttachment $attachment): ?string
    {
        if ($attachment->openai_file_id) {
            return $attachment->openai_file_id;
        }

        if ($attachment->mime !== 'application/pdf' || ! Storage::exists($attachment->path)) {
            return null;
        }

        $response = $this->http()->attach('file', (string) Storage::get($attachment->path), $attachment->name)
            ->post('files', ['purpose' => 'user_data']);
        $this->guard($response);
        $attachment->forceFill(['openai_file_id' => $response->json('id')])->save();

        return $attachment->openai_file_id;
    }

    /** One PNG from the image model, as bytes. */
    public function image(string $model, string $prompt, string $size, string $quality): string
    {
        $response = $this->http()->timeout(240)->post('images/generations', [
            'model' => $model, 'prompt' => $prompt, 'size' => $size, 'quality' => $quality, 'n' => 1,
        ]);
        $this->guard($response);

        if ($b64 = $response->json('data.0.b64_json')) {
            return (string) base64_decode($b64, true);
        }
        if ($url = $response->json('data.0.url')) {
            return Http::timeout(60)->get($url)->throw()->body();
        }

        throw new RuntimeException('OpenAI tidak mengirim gambar.');
    }

    /** Null when the key and model work, else why not, in words for the admin. */
    public function checkKey(string $key, string $model): ?string
    {
        if (trim($model) === '') {
            return 'Isi nama model GPT dulu.';
        }

        try {
            $response = $this->http($key)->timeout(20)->get('models/'.rawurlencode(trim($model)));
        } catch (\Throwable $e) {
            return 'OpenAI tidak bisa dihubungi: '.$e->getMessage();
        }

        return match (true) {
            $response->successful() => null,
            $response->status() === 401 => 'Kunci OpenAI ditolak. Periksa lagi kuncinya.',
            $response->status() === 404 => 'Model "'.trim($model).'" tidak ada di akun OpenAI ini.',
            default => 'OpenAI menolak ('.$response->status().'): '.($response->json('error.message') ?? 'tanpa keterangan'),
        };
    }

    /**
     * A Claude tool schema made fit for OpenAI strict mode: every property
     * required, the optional ones nullable, every object closed.
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    public static function strict(array $schema): array
    {
        return self::close(StrictSchema::of($schema));
    }

    private static function close(array $schema): array
    {
        if (is_array($schema['items'] ?? null)) {
            $schema['items'] = self::close($schema['items']);
        }

        if (($schema['type'] ?? null) !== 'object' && ! isset($schema['properties'])) {
            return $schema;
        }

        $required = $schema['required'] ?? [];
        $properties = [];
        foreach ((array) ($schema['properties'] ?? []) as $name => $property) {
            $property = self::close((array) $property);
            $properties[$name] = in_array($name, $required, true) ? $property : self::nullable($property);
        }

        $schema['type'] = 'object';
        $schema['properties'] = $properties ?: (object) [];
        $schema['required'] = array_keys($properties);
        $schema['additionalProperties'] = false;

        return $schema;
    }

    private static function nullable(array $property): array
    {
        if (isset($property['type'])) {
            $property['type'] = array_values(array_unique([...(array) $property['type'], 'null']));
        }
        if (isset($property['enum'])) {
            $property['enum'][] = null;
        }

        return $property;
    }

    /** @return array<string, mixed> */
    private function body(array $system, array $messages, string $effort): array
    {
        return [
            'model' => AiSettings::openaiModel(),
            'instructions' => implode("\n\n", array_filter(array_map(fn ($b) => $b['text'] ?? null, $system))),
            'input' => array_map($this->message(...), $messages),
            'max_output_tokens' => 16000,
            'reasoning' => ['effort' => $effort],
            'store' => false,
            'include' => ['reasoning.encrypted_content'],
        ];
    }

    /** A Claude-shaped message as a Responses input item. */
    private function message(array $message): array
    {
        $role = $message['role'] === 'assistant' ? 'assistant' : 'user';
        $content = $message['content'];

        if (is_string($content)) {
            return ['role' => $role, 'content' => $content];
        }

        $parts = [];
        foreach ($content as $block) {
            $type = $block['type'] ?? null;
            if ($type === 'text') {
                $parts[] = ['type' => $role === 'assistant' ? 'output_text' : 'input_text', 'text' => (string) $block['text']];
            } elseif ($type === 'input_file' || $type === 'input_text' || $type === 'input_image') {
                $parts[] = array_diff_key($block, ['cacheControl' => true]);
            }
        }

        return ['role' => $role, 'content' => $parts];
    }

    /** @return array<string, mixed> */
    private function respond(array $body): array
    {
        $response = $this->http()->post('responses', $body);
        $this->guard($response);

        return (array) $response->json();
    }

    private function event(string $chunk, Reply $reply, callable $onText): void
    {
        $data = '';
        foreach (explode("\n", $chunk) as $line) {
            if (str_starts_with($line, 'data:')) {
                $data .= ltrim(substr($line, 5));
            }
        }
        $event = json_decode($data, true);
        if (! is_array($event)) {
            return;
        }

        switch ($event['type'] ?? '') {
            case 'response.output_text.delta':
                $reply->text .= (string) $event['delta'];
                $onText((string) $event['delta']);
                break;
            case 'response.refusal.delta':
                $reply->stopReason = 'refusal';
                break;
            case 'response.completed':
            case 'response.incomplete':
                $this->usage($reply, $event['response'] ?? []);
                if (($event['response']['incomplete_details']['reason'] ?? null) === 'max_output_tokens') {
                    $reply->stopReason = 'max_tokens';
                }
                break;
            case 'response.failed':
                throw new RuntimeException('OpenAI gagal: '.($event['response']['error']['message'] ?? 'tanpa keterangan'));
            case 'error':
                throw new RuntimeException('OpenAI gagal: '.($event['message'] ?? $event['error']['message'] ?? 'tanpa keterangan'));
        }
    }

    /** The answer text and why it stopped. */
    private function finish(Reply $reply, array $data): void
    {
        foreach ($data['output'] ?? [] as $item) {
            foreach (($item['type'] ?? null) === 'message' ? ($item['content'] ?? []) : [] as $part) {
                if (($part['type'] ?? null) === 'output_text') {
                    $reply->text .= ($reply->text === '' ? '' : "\n\n").$part['text'];
                } elseif (($part['type'] ?? null) === 'refusal') {
                    $reply->stopReason = 'refusal';
                }
            }
        }

        if (($data['status'] ?? null) === 'incomplete' && ($data['incomplete_details']['reason'] ?? null) === 'max_output_tokens') {
            $reply->stopReason = 'max_tokens';
        } elseif ($reply->stopReason === null) {
            $reply->stopReason = 'end_turn';
        }
    }

    /** Adds this response's tokens; cached input counts as a cache read, as with Claude. */
    private function usage(Reply $reply, array $data): void
    {
        $usage = $data['usage'] ?? [];
        $cached = (int) ($usage['input_tokens_details']['cached_tokens'] ?? 0);
        $reply->inputTokens += max(0, (int) ($usage['input_tokens'] ?? 0) - $cached);
        $reply->outputTokens += (int) ($usage['output_tokens'] ?? 0);
        $reply->cacheReadTokens += $cached;
    }

    private function guard(Response $response): void
    {
        if ($response->failed()) {
            throw new RuntimeException('OpenAI gagal ('.$response->status().'): '.($response->json('error.message') ?? 'tanpa keterangan'));
        }
    }

    private function http(?string $key = null): PendingRequest
    {
        $key ??= AiSettings::openaiKey();
        if ($key === '') {
            throw new RuntimeException('Kunci OpenAI belum diisi.');
        }

        return Http::withToken($key)
            ->baseUrl(rtrim(config('services.openai.base_url') ?: 'https://api.openai.com/v1', '/'))
            ->acceptJson()
            ->timeout(180);
    }
}
