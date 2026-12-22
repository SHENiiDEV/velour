<?php

namespace App\Services\Payments\Paytech;

use App\Services\Payments\PaymentException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Тонкий клиент pay.tech Gateway API: Bearer = Shop API Key, JSON, только HTTPS.
 * POST не ретраим — повтор создал бы второй платёж; GET ретраим.
 */
class PaytechClient
{
    public function configured(): bool
    {
        return filled(config('velour.payments.paytech.api_key'));
    }

    /** @return array<string, mixed>  result из ответа */
    public function createPayment(array $payload): array
    {
        try {
            $response = $this->http()->post('/api/v1/payments', $payload);
        } catch (ConnectionException $e) {
            throw new PaymentException('pay.tech is unreachable: '.$e->getMessage(), previous: $e);
        }

        if (! $response->successful() || ! is_array($response->json('result'))) {
            Log::warning('pay.tech: create payment failed', [
                'status' => $response->status(),
                'body' => $response->json() ?? mb_substr($response->body(), 0, 1000),
                'referenceId' => $payload['referenceId'] ?? null,
            ]);

            throw new PaymentException('pay.tech rejected the payment request (HTTP '.$response->status().').');
        }

        return $response->json('result');
    }

    /** @return array<string, mixed>|null  result или null, если не нашли/ошибка */
    public function getPayment(string $id): ?array
    {
        try {
            $response = $this->http()->retry(2, 300, throw: false)->get('/api/v1/payments/'.rawurlencode($id));
        } catch (ConnectionException $e) {
            Log::warning('pay.tech: get payment unreachable', ['id' => $id, 'error' => $e->getMessage()]);

            return null;
        }

        if (! $response->successful()) {
            Log::warning('pay.tech: get payment failed', ['id' => $id, 'status' => $response->status()]);

            return null;
        }

        $result = $response->json('result');

        return is_array($result) ? $result : null;
    }

    /**
     * Webhook: заголовок Signature = HMAC-SHA256 от сырого JSON-тела ключом подписи магазина.
     * Принимаем hex (в любом регистре) и base64 — сравнение за постоянное время.
     */
    public function validSignature(string $body, ?string $signature): bool
    {
        $key = (string) config('velour.payments.paytech.signing_key');

        if ($key === '' || $signature === null || trim($signature) === '') {
            return false;
        }

        $signature = trim($signature);
        $raw = hash_hmac('sha256', $body, $key, true);

        return hash_equals(bin2hex($raw), strtolower($signature))
            || hash_equals(base64_encode($raw), $signature);
    }

    protected function http(): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('velour.payments.paytech.base_url'), '/'))
            ->withToken((string) config('velour.payments.paytech.api_key'))
            ->acceptJson()
            ->asJson()
            ->timeout((int) config('velour.payments.paytech.timeout', 20))
            ->connectTimeout(10);
    }
}
