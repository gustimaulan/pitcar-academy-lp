<?php

namespace App\Services\Kirimdev;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class KirimdevClient
{
    // Errors that will not go away by sending again: wrong key, unknown template, invalid number.
    private const FINAL_CODES = ['unauthorized', 'forbidden', 'template_not_found', 'template_not_approved', 'invalid_recipient', 'validation_error'];

    public function configured(): bool
    {
        return filled(config('kirimdev.api_key')) && filled(config('kirimdev.phone_number_id'));
    }

    /**
     * Sends an approved template. Returns ['ok' => bool, 'id' => ?string, 'error' => ?string, 'retry' => bool].
     *
     * @param  list<string>  $bodyParams
     */
    public function sendTemplate(string $phone, string $template, array $bodyParams, string $idempotencyKey): array
    {
        $url = config('kirimdev.base_url').'/'.config('kirimdev.phone_number_id').'/messages';

        $payload = [
            'messaging_product' => 'whatsapp',
            'to' => '+'.$phone,
            'type' => 'template',
            'template' => [
                'name' => $template,
                'language' => config('kirimdev.template_language'),
                'components' => [[
                    'type' => 'body',
                    'parameters' => array_map(fn (string $v) => ['type' => 'text', 'text' => self::paramText($v)], $bodyParams),
                ]],
            ],
        ];

        try {
            $response = Http::withToken((string) config('kirimdev.api_key'))
                ->withHeaders(['Idempotency-Key' => $idempotencyKey])
                ->acceptJson()
                ->timeout(10)
                ->post($url, $payload);
        } catch (ConnectionException $e) {
            return ['ok' => false, 'id' => null, 'error' => 'Koneksi ke kirimdev gagal: '.Str::limit($e->getMessage(), 200), 'retry' => true];
        }

        if ($response->successful()) {
            $status = strtolower((string) $response->json('data.status'));

            if ($status === 'failed') {
                return ['ok' => false, 'id' => $response->json('data.id'), 'error' => 'kirimdev menandai pesan gagal', 'retry' => false];
            }

            return ['ok' => true, 'id' => $response->json('data.id'), 'error' => null, 'retry' => false];
        }

        $code = (string) ($response->json('error.code') ?? 'http_'.$response->status());
        $message = (string) ($response->json('error.message') ?? Str::limit($response->body(), 300));

        return [
            'ok' => false,
            'id' => null,
            'error' => $code.': '.$message,
            'retry' => ! in_array($code, self::FINAL_CODES, true) && ($response->status() === 429 || $response->serverError() || $code === 'idempotency_in_progress'),
        ];
    }

    /**
     * Free-form text, only valid inside the 24 hour window (https://docs.kirimdev.com/sending/send-text/).
     * Same result shape as sendTemplate; a closed window comes back as a final error, never as a retry.
     *
     * @return array{ok: bool, id: ?string, error: ?string, retry: bool}
     */
    public function sendText(string $phone, string $text, string $idempotencyKey, ?string $phoneNumberId = null): array
    {
        $payload = [
            'messaging_product' => 'whatsapp',
            'to' => '+'.ltrim($phone, '+'),
            'type' => 'text',
            // preview_url lets WhatsApp show the checkout page card under the link.
            'text' => ['body' => $text, 'preview_url' => true],
        ];

        $response = $this->call('post', '/'.$this->numberId($phoneNumberId).'/messages', $payload, $idempotencyKey);

        if ($response instanceof Response && $response->successful()) {
            if (strtolower((string) $response->json('data.status')) === 'failed') {
                return ['ok' => false, 'id' => $response->json('data.id'), 'error' => 'kirimdev menandai pesan gagal', 'retry' => false];
            }

            return ['ok' => true, 'id' => $response->json('data.id'), 'error' => null, 'retry' => false];
        }

        return $this->failure($response);
    }

    /**
     * The id of the label with this name, created when it does not exist yet
     * (GET /labels, POST /labels: https://api.kirimdev.com/v1/openapi.json). Cached, since ids never change.
     */
    public function labelId(string $name): ?string
    {
        $key = 'kirimdev.label.'.md5(mb_strtolower($name));

        if ($cached = Cache::get($key)) {
            return $cached;
        }

        $cursor = null;

        for ($page = 0; $page < 10; $page++) {
            $response = $this->call('get', '/labels', array_filter(['limit' => 100, 'cursor' => $cursor]));

            if (! $response instanceof Response || ! $response->successful()) {
                return null;
            }

            foreach ((array) $response->json('data', []) as $label) {
                if (mb_strtolower((string) ($label['name'] ?? '')) === mb_strtolower($name) && ! empty($label['id'])) {
                    Cache::put($key, $label['id'], now()->addDay());

                    return $label['id'];
                }
            }

            $cursor = $response->json('next_cursor');

            if (! $response->json('has_more') || ! $cursor) {
                break;
            }
        }

        $created = $this->call('post', '/labels', ['name' => mb_substr($name, 0, 50), 'color' => 'red'], 'wa-label-'.md5(mb_strtolower($name)));

        if ($created instanceof Response && $created->successful() && $created->json('data.id')) {
            Cache::put($key, $created->json('data.id'), now()->addDay());

            return $created->json('data.id');
        }

        return null;
    }

    public function forgetLabel(string $name): void
    {
        Cache::forget('kirimdev.label.'.md5(mb_strtolower($name)));
    }

    /** The kirimdev contact id (ctc_*) for a phone, or null when kirimdev has no such contact. */
    public function contactIdForPhone(string $phone, ?string $phoneNumberId = null): ?string
    {
        $response = $this->call('get', '/'.$this->numberId($phoneNumberId).'/contacts', ['phone' => '+'.ltrim($phone, '+'), 'limit' => 1]);

        return $response instanceof Response && $response->successful() ? $response->json('data.0.id') : null;
    }

    /**
     * Labels a contact; kirimdev copies it to the contact's conversation. Attaching twice is a no-op.
     *
     * @return array{ok: bool, id: ?string, error: ?string, retry: bool}
     */
    public function attachContactLabel(string $contactId, string $labelId, ?string $phoneNumberId = null): array
    {
        $response = $this->call('post', '/'.$this->numberId($phoneNumberId).'/contacts/'.$contactId.'/labels', ['label_id' => $labelId], 'wa-label-'.$contactId.'-'.$labelId);

        return $response instanceof Response && $response->successful()
            ? ['ok' => true, 'id' => null, 'error' => null, 'retry' => false]
            : $this->failure($response);
    }

    /** @return array{ok: bool, id: ?string, error: ?string, retry: bool} */
    public function detachContactLabel(string $contactId, string $labelId, ?string $phoneNumberId = null): array
    {
        $response = $this->call('delete', '/'.$this->numberId($phoneNumberId).'/contacts/'.$contactId.'/labels/'.$labelId);

        // Already gone counts as done.
        return $response instanceof Response && ($response->successful() || $response->status() === 404)
            ? ['ok' => true, 'id' => null, 'error' => null, 'retry' => false]
            : $this->failure($response);
    }

    private function numberId(?string $phoneNumberId): string
    {
        return $phoneNumberId ?: (string) config('kirimdev.phone_number_id');
    }

    /** Null when the connection itself failed. */
    private function call(string $method, string $path, array $data = [], ?string $idempotencyKey = null): ?Response
    {
        try {
            $request = Http::withToken((string) config('kirimdev.api_key'))->acceptJson()->timeout(10);

            if ($idempotencyKey !== null) {
                $request = $request->withHeaders(['Idempotency-Key' => $idempotencyKey]);
            }

            return $method === 'get'
                ? $request->get(config('kirimdev.base_url').$path, $data)
                : $request->{$method}(config('kirimdev.base_url').$path, $data);
        } catch (ConnectionException $e) {
            report($e);

            return null;
        }
    }

    /** @return array{ok: false, id: null, error: string, retry: bool} */
    private function failure(?Response $response): array
    {
        if ($response === null) {
            return ['ok' => false, 'id' => null, 'error' => 'Koneksi ke kirimdev gagal', 'retry' => true];
        }

        $code = (string) ($response->json('error.code') ?? 'http_'.$response->status());
        $message = (string) ($response->json('error.message') ?? Str::limit($response->body(), 300));

        return [
            'ok' => false,
            'id' => null,
            'error' => $code.': '.$message,
            'retry' => ! in_array($code, self::FINAL_CODES, true) && ($response->status() === 429 || $response->serverError() || $code === 'idempotency_in_progress'),
        ];
    }

    /** Meta rejects template values with newlines, tabs or more than four spaces in a row. */
    private static function paramText(string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', $value) ?? '');
    }
}
