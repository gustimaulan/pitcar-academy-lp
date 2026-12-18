<?php

namespace Tests\Feature\CsBot;

use App\CsBot\Tebar\McpTebarClient;
use App\CsBot\Tebar\TebarError;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class McpTebarClientTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['csbot.tebar.api_key' => 'tb_live_test', 'csbot.tebar.mcp_url' => 'https://api.tebar.app/mcp']);
    }

    /** Answers the handshake, then $toolResponse for the tool call. */
    private function fake(callable $toolResponse): void
    {
        Http::fake(function (Request $request) use ($toolResponse) {
            $body = $request->data();

            return match ($body['method'] ?? null) {
                'initialize' => Http::response(['jsonrpc' => '2.0', 'id' => $body['id'], 'result' => ['protocolVersion' => '2025-06-18']], 200, ['Mcp-Session-Id' => 'sess-1']),
                'notifications/initialized' => Http::response('', 202),
                default => $toolResponse($body),
            };
        });
    }

    private function toolResult(int $id, array $payload, bool $isError = false): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => ['content' => [['type' => 'text', 'text' => json_encode($payload)]], 'isError' => $isError]];
    }

    public function test_it_reads_a_json_answer_and_sends_the_key_the_session_and_the_arguments(): void
    {
        $this->fake(fn (array $body) => Http::response($this->toolResult($body['id'], ['data' => [['id' => 'c1', 'text' => 'Halo']], 'next_cursor' => 'abc'])));

        $page = (new McpTebarClient)->unrepliedComments();

        $this->assertSame('c1', $page['data'][0]['id']);
        $this->assertSame('abc', $page['next_cursor']);

        Http::assertSent(fn (Request $r) => ($r->data()['method'] ?? null) === 'tools/call'
            && $r->hasHeader('Authorization', 'Bearer tb_live_test')
            && $r->hasHeader('Mcp-Session-Id', 'sess-1')
            && $r->data()['params']['name'] === 'list_comments'
            && (array) $r->data()['params']['arguments'] == ['status' => 'unreplied', 'refresh' => true, 'limit' => 50]);
    }

    public function test_a_client_for_a_workspace_names_it_on_every_request(): void
    {
        $this->fake(fn (array $body) => Http::response($this->toolResult($body['id'], ['data' => [], 'next_cursor' => null])));

        (new McpTebarClient)->forProfile('purwokerto')->openConversations();

        Http::assertSentCount(3);
        Http::assertSent(fn (Request $r) => ($r->data()['method'] ?? null) === 'initialize' && $r->hasHeader('Tebar-Profile', 'purwokerto'));
        Http::assertSent(fn (Request $r) => ($r->data()['method'] ?? null) === 'tools/call' && $r->hasHeader('Tebar-Profile', 'purwokerto'));
    }

    public function test_it_reads_an_event_stream_answer(): void
    {
        $this->fake(fn (array $body) => Http::response(
            "event: message\ndata: ".json_encode($this->toolResult($body['id'], ['conversation' => ['id' => 'v1'], 'messages' => [['direction' => 'in', 'text' => 'Halo']]]))."\n\n",
            200,
            ['Content-Type' => 'text/event-stream'],
        ));

        $result = (new McpTebarClient)->conversation('v1');

        $this->assertSame('v1', $result['conversation']['id']);
        $this->assertSame('Halo', $result['messages'][0]['text']);
    }

    public function test_the_handshake_happens_once_per_client(): void
    {
        $this->fake(fn (array $body) => Http::response($this->toolResult($body['id'], ['ok' => true])));

        $client = new McpTebarClient;
        $client->replyToComment('c1', 'Siap kak');
        $client->setCommentStatus('c1', 'replied');

        Http::assertSentCount(4); // initialize, initialized, and the two tools
    }

    public function test_a_tool_error_is_a_permanent_failure(): void
    {
        $this->fake(fn (array $body) => Http::response($this->toolResult($body['id'], ['error' => 'window closed'], isError: true)));

        try {
            (new McpTebarClient)->sendDm('v1', 'Halo');
            $this->fail('Expected a TebarError');
        } catch (TebarError $e) {
            $this->assertFalse($e->temporary);
        }
    }

    public function test_a_503_may_be_retried(): void
    {
        $this->fake(fn () => Http::response('busy', 503));

        try {
            (new McpTebarClient)->sendDm('v1', 'Halo');
            $this->fail('Expected a TebarError');
        } catch (TebarError $e) {
            $this->assertTrue($e->temporary);
        }
    }

    public function test_a_500_is_never_retried_because_the_reply_may_be_out(): void
    {
        $this->fake(fn () => Http::response('boom', 500));

        try {
            (new McpTebarClient)->sendDm('v1', 'Halo');
            $this->fail('Expected a TebarError');
        } catch (TebarError $e) {
            $this->assertFalse($e->temporary);
        }
    }

    public function test_without_a_key_nothing_is_sent(): void
    {
        config(['csbot.tebar.api_key' => null]);
        Http::fake();

        $client = new McpTebarClient;
        $this->assertFalse($client->configured());

        $this->expectException(TebarError::class);
        $client->unrepliedComments();
    }
}
