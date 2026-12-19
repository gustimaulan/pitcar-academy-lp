<?php

namespace Tests\Feature\WhatsAppAi;

use App\Enums\CourseStatus;
use App\Models\Course;
use App\Models\User;
use App\Services\Ai\Claude;
use App\Services\Ai\Reply;
use App\Services\Kirimdev\WebhookSignature;
use App\Services\WhatsAppAi\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;

abstract class WhatsAppAiTestCase extends TestCase
{
    use RefreshDatabase;

    protected const SECRET = 'whsec_test_secret';

    protected const PHONE = '628111111111';

    protected FakeWaClaude $claude;

    /** What kirimdev answers to a send; null = accept. Tests flip it to simulate an outage or a refusal. */
    protected ?\Closure $sendResponse = null;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'kirimdev.webhook_secret' => self::SECRET,
            'kirimdev.api_key' => 'key_test',
            'kirimdev.phone_number_id' => '106540352242922',
            'lms.frontend_url' => 'https://academy.pitcar.co.id',
            'doku.client_id' => 'doku-client',
            'doku.secret_key' => 'doku-secret',
            'doku.payment_methods' => [],
        ]);

        $this->claude = new FakeWaClaude;
        $this->app->instance(Claude::class, $this->claude);

        Course::create(['title' => 'Kelas AC Mobil', 'slug' => 'kelas-online-ac', 'price' => 149000, 'strike_price' => 299000, 'summary' => 'Dasar AC mobil.', 'status' => CourseStatus::Published]);
        Settings::put('enabled', true);
    }

    protected function fixture(string $name): array
    {
        return json_decode(file_get_contents(base_path('tests/Fixtures/kirimdev/'.$name.'.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    /** An inbound text message, from the real payload shape, stamped "now" so the 24 hour window is open. */
    protected function text(string $body, string $wamid, ?int $at = null, string $phone = self::PHONE): array
    {
        $payload = $this->fixture('message_received_text');
        $message = &$payload['entry'][0]['changes'][0]['value']['messages'][0];
        $message['id'] = $wamid;
        $message['from'] = $phone;
        $message['text']['body'] = $body;
        $message['timestamp'] = (string) ($at ?? now()->timestamp);
        $payload['entry'][0]['changes'][0]['value']['contacts'][0]['wa_id'] = $phone;

        return $payload;
    }

    /** Posts a payload the way kirimdev does: raw JSON bytes, signed over "{t}.{body}". */
    protected function deliver(array $payload, string $event = 'message.received', ?string $secret = self::SECRET, ?int $signedAt = null, ?string $header = null): TestResponse
    {
        $raw = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $server = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_KIRIM_EVENT' => $event,
        ];

        if ($header !== null) {
            $server['HTTP_X_KIRIM_SIGNATURE'] = $header;
        } elseif ($secret !== null) {
            $server['HTTP_X_KIRIM_SIGNATURE'] = WebhookSignature::sign($raw, $secret, $signedAt);
        }

        return $this->call('POST', '/api/webhooks/kirimdev', [], [], [], $server, $raw);
    }

    /** kirimdev accepts every send; returns the fake so tests can read what was sent. */
    protected function fakeKirimdev(): void
    {
        Http::fake([
            'api.kirimdev.com/v1/*/messages' => fn () => $this->sendResponse
                ? ($this->sendResponse)()
                : Http::response(['data' => ['id' => 'msg_OUT'.uniqid(), 'status' => 'queued'], 'request_id' => 'req_1'], 200),
            'api.kirimdev.com/v1/labels*' => fn ($request) => $request->method() === 'GET'
                ? Http::response(['data' => [['id' => 'lbl_01HXYZABCDEFGHJKMNPQRSTVWX', 'name' => 'butuh-cs', 'color' => 'red']], 'has_more' => false, 'next_cursor' => null])
                : Http::response(['data' => ['id' => 'lbl_NEW']], 200),
            'api.kirimdev.com/v1/*/contacts/*/labels*' => Http::response(['data' => ['attached' => true]], 200),
            '*' => Http::response(['error' => ['code' => 'unexpected', 'message' => 'Unfaked URL']], 500),
        ]);
    }

    /** @return list<array<string, mixed>> JSON bodies of the text messages sent to kirimdev */
    protected function sentTexts(): array
    {
        return collect(Http::recorded())
            ->filter(fn ($pair) => str_ends_with($pair[0]->url(), '/messages') && $pair[0]->method() === 'POST')
            ->map(fn ($pair) => $pair[0]->data())
            ->values()->all();
    }

    protected function admin(): User
    {
        return User::factory()->create(['role' => 'admin', 'is_active' => true]);
    }
}

/** Claude without the network: answers with whatever the test scripted. */
class FakeWaClaude extends Claude
{
    public bool $on = true;

    public bool $fail = false;

    /** @var list<array<string, mixed>> */
    public array $calls = [];

    /** @var list<?array<string, mixed>> next tool inputs, in order; the last one repeats */
    public array $script = [];

    public function configured(): bool
    {
        return $this->on;
    }

    public function decide(array $system, array $messages, array $tool, ?string $model = null, int $maxTokens = 1500, string $effort = 'low'): array
    {
        $this->calls[] = compact('system', 'messages', 'tool', 'model', 'effort');

        if ($this->fail) {
            throw new RuntimeException('overloaded');
        }

        $input = count($this->script) > 1
            ? array_shift($this->script)
            : (array_key_exists(0, $this->script) ? $this->script[0] : ['intent' => 'tanya_kelas', 'reply_text' => 'Halo kak, ada yang bisa dibantu?', 'handoff' => false]);

        $reply = new Reply;
        $reply->inputTokens = 900;
        $reply->outputTokens = 60;
        $reply->cacheReadTokens = 2000;

        return ['input' => $input, 'reply' => $reply];
    }
}
