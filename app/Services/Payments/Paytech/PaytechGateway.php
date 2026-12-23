<?php

namespace App\Services\Payments\Paytech;

use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Services\Payments\PaymentException;
use App\Services\Payments\PaymentGateway;
use App\Services\Payments\PaymentIntent;
use App\Services\Payments\PaymentSettlement;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * pay.tech — стандартный redirect flow (hosted checkout):
 * 1) POST /api/v1/payments → redirectUrl, покупатель вводит карту на странице pay.tech (3DS там же);
 * 2) возврат на returnUrl → сверка статуса через GET /api/v1/payments/{id};
 * 3) webhook с подписью HMAC-SHA256 — финальный статус, даже если покупатель закрыл вкладку.
 */
class PaytechGateway implements PaymentGateway
{
    public function __construct(
        protected PaytechClient $client,
        protected PaymentSettlement $settlement,
    ) {}

    public function name(): string
    {
        return 'paytech';
    }

    public function confirmsAsynchronously(): bool
    {
        return true;
    }

    public function initiate(Order $order): PaymentIntent
    {
        if (! $this->client->configured()) {
            throw new PaymentException('pay.tech is not configured (PAYTECH_API_KEY is empty).');
        }

        // Открытая сессия оплаты свежее N минут — ведём туда же, а не создаём второй платёж
        // (покупатель мог вернуться назад со страницы оплаты).
        if ($reusable = $this->reusableCheckout($order)) {
            return $reusable;
        }

        $result = $this->client->createPayment($this->payload($order));

        $payment = $order->payments()->create([
            'provider' => $this->name(),
            'provider_ref' => $result['id'] ?? null,
            'status' => PaymentStatus::Pending,
            'amount_cents' => $order->total_cents,
            'currency' => $order->currency,
            'payload' => [
                'state' => $result['state'] ?? null,
                'redirectUrl' => $result['redirectUrl'] ?? null,
                'events' => [['at' => now()->toIso8601String(), 'id' => $result['id'] ?? null, 'state' => $result['state'] ?? null]],
            ],
        ]);

        if (empty($result['redirectUrl'])) {
            Log::warning('pay.tech: no redirectUrl in response', ['order' => $order->number, 'state' => $result['state'] ?? null]);

            throw new PaymentException('pay.tech did not return a checkout URL.');
        }

        return new PaymentIntent($payment, $result['redirectUrl']);
    }

    public function handleWebhook(Request $request): ?Payment
    {
        $body = $request->getContent();

        if (! $this->client->validSignature($body, $request->header('Signature'))) {
            Log::warning('pay.tech webhook: invalid signature', ['ip' => $request->ip()]);

            return null;
        }

        $data = json_decode($body, true);
        if (! is_array($data) || empty($data['id'])) {
            return null;
        }

        // Возврат, созданный в кабинете pay.tech, приходит отдельным платежом с parentPaymentId.
        if (strtoupper((string) ($data['paymentType'] ?? '')) === 'REFUND') {
            $parent = Payment::where('provider', $this->name())->where('provider_ref', $data['parentPaymentId'] ?? '')->first();
            if ($parent) {
                $this->settlement->applyRefund($parent, $data);
            }

            return $parent;
        }

        $payment = Payment::where('provider', $this->name())->where('provider_ref', $data['id'])->first();
        if (! $payment) {
            Log::warning('pay.tech webhook: unknown payment', ['id' => $data['id'], 'referenceId' => $data['referenceId'] ?? null]);

            return null;
        }

        // Подпись верна, но перед зачислением всё равно спрашиваем API — источник правды.
        if (config('velour.payments.paytech.verify_via_api')) {
            $fresh = $this->client->getPayment($data['id']);
            if ($fresh === null) {
                // API недоступен: оплату не зачисляем по одному webhook, дождёмся повтора или возврата покупателя.
                return $payment;
            }
            $data = $fresh;
        }

        return $this->settlement->apply($payment, $data);
    }

    public function refresh(Payment $payment): Payment
    {
        if ($payment->provider_ref === null || in_array($payment->status, [PaymentStatus::Succeeded, PaymentStatus::Refunded], true)) {
            return $payment;
        }

        $result = $this->client->getPayment($payment->provider_ref);

        return $result ? $this->settlement->apply($payment, $result) : $payment;
    }

    protected function reusableCheckout(Order $order): ?PaymentIntent
    {
        /** @var Payment|null $last */
        $last = $order->payments()->where('provider', $this->name())->latest('id')->first();

        if (! $last || $last->status !== PaymentStatus::Pending || empty($last->payload['redirectUrl'])) {
            return null;
        }

        if ($last->created_at?->lt(now()->subMinutes((int) config('velour.payments.paytech.checkout_reuse_minutes', 30)))) {
            return null;
        }

        $last = $this->refresh($last);

        return $last->status === PaymentStatus::Pending && strtoupper((string) ($last->payload['state'] ?? '')) === 'CHECKOUT'
            ? new PaymentIntent($last, $last->payload['redirectUrl'])
            : null;
    }

    /** Тело POST /api/v1/payments. Описание — нейтральное: его видит покупатель и банк. */
    protected function payload(Order $order): array
    {
        $address = (array) $order->shipping_address;
        [$first, $last] = $this->splitName((string) ($address['name'] ?? ''));
        $request = request();
        $ip = $this->customerIp($request?->ip());

        return array_filter([
            'referenceId' => $order->number,
            'paymentType' => 'DEPOSIT',
            'amount' => round($order->total_cents / 100, 2),
            'currency' => $order->currency,
            'description' => 'Order '.$order->number.' — '.config('velour.company.trading_name', 'VELOUR'),
            'customer' => array_filter([
                'referenceId' => $order->user_id ? 'user-'.$order->user_id : null,
                'firstName' => $first,
                'lastName' => $last,
                'email' => $order->email,
                'phone' => $this->phone($order->phone),
                'locale' => 'en',
                'ip' => $ip,
            ], fn ($v) => $v !== null && $v !== ''),
            'billingAddress' => array_filter([
                'addressLine1' => Str::limit((string) ($address['line1'] ?? ''), 300, ''),
                'addressLine2' => Str::limit((string) ($address['line2'] ?? ''), 300, ''),
                'city' => Str::limit((string) ($address['city'] ?? ''), 50, ''),
                'countryCode' => strtoupper((string) ($address['country'] ?? '')),
                'postalCode' => Str::limit((string) ($address['postcode'] ?? ''), 12, ''),
            ], fn ($v) => $v !== ''),
            // {id} pay.tech подставит сам — по нему пустим покупателя, даже если сессия потерялась.
            'returnUrl' => route('checkout.return', $order).'?pid={id}',
            'webhookUrl' => route('payments.webhook', ['provider' => $this->name()]),
            // Staging pay.tech пропускает только IP из своего списка — по их просьбе дублируем его в consumer.
            'consumer' => $this->testMode() ? ['ip' => $ip] : null,
        ], fn ($v) => $v !== null && $v !== []);
    }

    protected function testMode(): bool
    {
        return (bool) config('velour.payments.paytech.test_mode');
    }

    /** В тестовом режиме вместо IP покупателя — IP, выданный pay.tech для staging. */
    protected function customerIp(?string $real): ?string
    {
        return $this->testMode() ? (string) config('velour.payments.paytech.test_ip') : $real;
    }

    /** @return array{0:?string,1:?string} */
    protected function splitName(string $name): array
    {
        $parts = preg_split('/\s+/u', trim($name), 2) ?: [];

        return [
            isset($parts[0]) && $parts[0] !== '' ? Str::limit($parts[0], 128, '') : null,
            isset($parts[1]) ? Str::limit($parts[1], 128, '') : null,
        ];
    }

    /**
     * pay.tech ждёт «код страны пробел номер» без «+». Код страны из строки надёжно
     * не выделить, поэтому передаём телефон только если он уже в этом формате.
     */
    protected function phone(?string $phone): ?string
    {
        if ($phone === null) {
            return null;
        }

        $normalized = preg_replace('/[^\d ]/', '', ltrim(trim($phone), '+'));
        $normalized = preg_replace('/\s+/', ' ', trim((string) $normalized));

        return preg_match('/^\d{1,4} \d{4,14}$/', $normalized) && strlen($normalized) <= 18 ? $normalized : null;
    }
}
