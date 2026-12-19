<?php

namespace App\CsBot\Tebar;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Tebar through its MCP server (Streamable HTTP): each call is one JSON-RPC
 * "tools/call" request. The server may answer with plain JSON or with an
 * event stream that carries the same JSON, so both are read.
 */
class McpTebarClient implements TebarClient
{
    private const PROTOCOL = '2025-06-18';

    private bool $initialized = false;

    private ?string $session = null;

    private int $nextId = 1;

    private ?string $profile = null;

    public function forProfile(?string $profile): static
    {
        // A copy with its own handshake: the workspace is chosen per connection.
        $client = new static;
        $client->profile = filled($profile) ? (string) $profile : null;

        return $client;
    }

    public function configured(): bool
    {
        return filled(config('csbot.tebar.api_key')) && filled(config('csbot.tebar.mcp_url'));
    }

    public function unrepliedComments(?string $cursor = null): array
    {
        return $this->page($this->tool('list_comments', array_filter([
            'status' => 'unreplied', 'refresh' => $cursor === null, 'limit' => 50, 'cursor' => $cursor,
        ], fn ($v) => $v !== null)));
    }

    public function openConversations(?string $cursor = null): array
    {
        return $this->page($this->tool('list_conversations', array_filter([
            'status' => 'open', 'limit' => 50, 'cursor' => $cursor,
        ], fn ($v) => $v !== null)));
    }

    public function conversation(string $id): array
    {
        $result = $this->tool('get_conversation', ['conversation_id' => $id, 'limit' => 20]);

        return [
            'conversation' => (array) ($result['conversation'] ?? []),
            'messages' => array_values((array) ($result['messages'] ?? [])),
        ];
    }

    public function accounts(): array
    {
        return array_values(array_filter((array) ($this->tool('list_accounts', [])['accounts'] ?? []), 'is_array'));
    }

    public function posts(string $accountId, int $limit = 30): array
    {
        return $this->page($this->tool('list_posts', ['account_id' => $accountId, 'limit' => min(50, max(1, $limit))]))['data'];
    }

    public function replyToComment(string $commentId, string $text): void
    {
        $this->tool('reply_to_comment', ['comment_id' => $commentId, 'text' => $text]);
    }

    public function sendDm(string $conversationId, string $text): void
    {
        $this->tool('send_dm', ['conversation_id' => $conversationId, 'text' => $text]);
    }

    public function setCommentStatus(string $commentId, string $status): void
    {
        $this->tool('set_comment_status', ['comment_id' => $commentId, 'status' => $status]);
    }

    public function markConversationDone(string $conversationId): void
    {
        $this->tool('set_conversation_status', ['conversation_id' => $conversationId, 'status' => 'done']);
    }

    public function hideComment(string $commentId): void
    {
        $this->tool('hide_comment', ['comment_id' => $commentId, 'hidden' => true]);
    }

    /** @return array{data: list<array<string, mixed>>, next_cursor: ?string} */
    private function page(array $result): array
    {
        return [
            'data' => array_values(array_filter((array) ($result['data'] ?? []), 'is_array')),
            'next_cursor' => isset($result['next_cursor']) && $result['next_cursor'] !== '' ? (string) $result['next_cursor'] : null,
        ];
    }

    /**
     * Calls one Tebar tool and returns its result as an array.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function tool(string $name, array $arguments): array
    {
        if (! $this->configured()) {
            throw new TebarError('CSBOT_TEBAR_API_KEY belum diisi.');
        }

        $this->initialize();

        $result = $this->rpc('tools/call', ['name' => $name, 'arguments' => (object) $arguments]);
        $text = collect((array) ($result['content'] ?? []))->where('type', 'text')->pluck('text')->implode("\n");

        if (! empty($result['isError'])) {
            throw new TebarError('Tebar menolak '.$name.': '.str($text)->squish()->limit(300));
        }

        if (isset($result['structuredContent']) && is_array($result['structuredContent'])) {
            return $result['structuredContent'];
        }

        $decoded = json_decode($text, true);

        return is_array($decoded) ? $decoded : [];
    }

    /** The MCP handshake, once per instance. A server that keeps a session returns its id here. */
    private function initialize(): void
    {
        if ($this->initialized) {
            return;
        }

        $this->rpc('initialize', [
            'protocolVersion' => self::PROTOCOL,
            'capabilities' => (object) [],
            'clientInfo' => ['name' => 'pitcar-cs-bot', 'version' => '1.0'],
        ]);
        $this->initialized = true;

        try {
            $this->request()->post((string) config('csbot.tebar.mcp_url'), ['jsonrpc' => '2.0', 'method' => 'notifications/initialized']);
        } catch (ConnectionException) {
            // Only a courtesy to the server; the calls that matter report their own failures.
        }
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed> the JSON-RPC result
     */
    private function rpc(string $method, array $params): array
    {
        $id = $this->nextId++;

        try {
            $response = $this->request()->post((string) config('csbot.tebar.mcp_url'), [
                'jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params,
            ]);
        } catch (ConnectionException $e) {
            throw new TebarError('Tebar tidak bisa dihubungi: '.str($e->getMessage())->limit(200));
        }

        if ($response->failed()) {
            throw new TebarError('Tebar menjawab HTTP '.$response->status().'.', in_array($response->status(), [429, 503], true));
        }

        if ($session = $response->header('Mcp-Session-Id')) {
            $this->session = $session;
        }

        $message = $this->message($response, $id);

        if (isset($message['error'])) {
            throw new TebarError('Tebar: '.str((string) ($message['error']['message'] ?? 'error'))->limit(300));
        }

        return (array) ($message['result'] ?? []);
    }

    /** The JSON-RPC response with our id, from a JSON body or from the "data:" lines of an event stream. */
    private function message(Response $response, int $id): array
    {
        $body = (string) $response->body();

        if (! str_contains((string) $response->header('Content-Type'), 'text/event-stream')) {
            $decoded = json_decode($body, true);

            return is_array($decoded) ? $decoded : throw new TebarError('Jawaban Tebar tidak bisa dibaca.');
        }

        foreach (preg_split('/\r?\n\r?\n/', $body) ?: [] as $event) {
            $data = collect(preg_split('/\r?\n/', $event) ?: [])
                ->filter(fn (string $line) => str_starts_with($line, 'data:'))
                ->map(fn (string $line) => ltrim(substr($line, 5)))
                ->implode("\n");
            $decoded = $data === '' ? null : json_decode($data, true);

            if (is_array($decoded) && ($decoded['id'] ?? null) === $id) {
                return $decoded;
            }
        }

        throw new TebarError('Jawaban Tebar tidak bisa dibaca.');
    }

    private function request(): PendingRequest
    {
        return Http::withToken((string) config('csbot.tebar.api_key'))
            ->withHeaders(array_filter([
                'Accept' => 'application/json, text/event-stream',
                'MCP-Protocol-Version' => $this->initialized ? self::PROTOCOL : null,
                'Mcp-Session-Id' => $this->session,
                'Tebar-Profile' => $this->profile,
            ]))
            ->asJson()
            ->timeout((int) config('csbot.tebar.timeout', 30));
    }
}
