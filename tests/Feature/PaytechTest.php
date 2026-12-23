<?php

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Http\Middleware\EnsureAgeVerified;
use App\Mail\OrderConfirmationMail;
use App\Models\Order;
use App\Models\Payment;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;

const PT_ID = 'a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6';
const PT_REDIRECT = 'https://engine-sandbox.pay.tech/checkout/abc';

beforeEach(function () {
    $this->withCookie(EnsureAgeVerified::COOKIE, EnsureAgeVerified::VALUE);

    config([
        'velour.payments.default' => 'paytech',
        'velour.payments.paytech.base_url' => 'https://engine-sandbox.pay.tech',
        'velour.payments.paytech.api_key' => 'test-api-key',
        'velour.payments.paytech.signing_key' => 'test-signing-key',
        'velour.payments.paytech.verify_via_api' => true,
    ]);

    Mail::fake();
});

/** Ответ pay.tech на создание и на запрос статуса. */
function fakePaytech(string $state = 'COMPLETED', ?float $amount = null): void
{
    Http::fake(function (HttpRequest $request) use ($state, $amount) {
        if ($request->method() === 'POST') {
            return Http::response(['timestamp' => now()->toIso8601String(), 'status' => 200, 'result' => [
                'id' => PT_ID, 'state' => 'CHECKOUT', 'redirectUrl' => PT_REDIRECT,
            ]]);
        }

        $order = Order::first();

        return Http::response(['result' => [
            'id' => PT_ID,
            'referenceId' => $order->number,
            'paymentType' => 'DEPOSIT',
            'state' => $state,
            'amount' => $amount ?? $order->total_cents / 100,
            'currency' => $order->currency,
        ]]);
    });
}

function signedWebhook($test, array $body, ?string $key = 'test-signing-key')
{
    $json = json_encode($body);

    return $test->call('POST', '/webhooks/payments/paytech', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_SIGNATURE' => hash_hmac('sha256', $json, (string) $key),
    ], $json);
}

it('creates a pay.tech payment and redirects the customer to the hosted page', function () {
    fakePaytech();

    [, $response] = placeOrder($this, ['phone' => '+44 7700900123']);

    $order = Order::first();
    $payment = $order->payments()->first();

    $response->assertRedirect(PT_REDIRECT);
    expect($payment->provider)->toBe('paytech')
        ->and($payment->provider_ref)->toBe(PT_ID)
        ->and($payment->status)->toBe(PaymentStatus::Pending);

    Http::assertSent(function (HttpRequest $request) use ($order) {
        return $request->url() === 'https://engine-sandbox.pay.tech/api/v1/payments'
            && $request->hasHeader('Authorization', 'Bearer test-api-key')
            && $request['paymentType'] === 'DEPOSIT'
            && $request['referenceId'] === $order->number
            && abs((float) $request['amount'] - $order->total_cents / 100) < 0.001
            && $request['currency'] === $order->currency
            && $request['customer']['email'] === 'guest@example.com'
            && $request['customer']['phone'] === '44 7700900123'
            && $request['billingAddress']['countryCode'] === 'LV'
            && str_contains($request['returnUrl'], "/checkout/{$order->number}/return?pid={id}")
            && str_ends_with($request['webhookUrl'], '/webhooks/payments/paytech');
    });

    // Письмо — только после оплаты.
    Mail::assertNotQueued(OrderConfirmationMail::class);
});

it('marks the order paid on a signed COMPLETED webhook, once', function () {
    fakePaytech('COMPLETED');
    placeOrder($this);

    $body = ['id' => PT_ID, 'state' => 'COMPLETED', 'paymentType' => 'DEPOSIT'];
    signedWebhook($this, $body)->assertOk();
    signedWebhook($this, $body)->assertOk();

    $order = Order::first();
    expect($order->status)->toBe(OrderStatus::Paid)
        ->and($order->paid_at)->not->toBeNull()
        ->and($order->payments()->first()->status)->toBe(PaymentStatus::Succeeded);

    Mail::assertQueued(OrderConfirmationMail::class, 1);
});

it('ignores a webhook with a wrong signature', function () {
    fakePaytech('COMPLETED');
    placeOrder($this);

    signedWebhook($this, ['id' => PT_ID, 'state' => 'COMPLETED'], 'forged-key')->assertOk();

    expect(Order::first()->status)->toBe(OrderStatus::Pending);
});

it('trusts the API over the webhook body', function () {
    fakePaytech('DECLINED');
    placeOrder($this);

    signedWebhook($this, ['id' => PT_ID, 'state' => 'COMPLETED']);

    expect(Order::first()->status)->toBe(OrderStatus::Pending)
        ->and(Payment::first()->status)->toBe(PaymentStatus::Failed);
});

it('does not mark the order paid when the amount does not match', function () {
    fakePaytech('COMPLETED', amount: 1.00);
    placeOrder($this);

    signedWebhook($this, ['id' => PT_ID, 'state' => 'COMPLETED']);

    expect(Order::first()->status)->toBe(OrderStatus::Pending)
        ->and(Payment::first()->payload['amount_mismatch'] ?? false)->toBeTrue();
});

it('sends a returning customer to success once the payment is completed', function () {
    fakePaytech('COMPLETED');
    placeOrder($this);
    $order = Order::first();

    $this->get("/checkout/{$order->number}/return?pid=".PT_ID)
        ->assertRedirect(route('checkout.success', $order));

    expect($order->fresh()->status)->toBe(OrderStatus::Paid);

    $this->get(route('checkout.success', $order))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('checkout/success'));
});

it('lets the customer back in by the payment id even without a session', function () {
    fakePaytech('COMPLETED');
    placeOrder($this);
    $order = Order::first();

    $this->flushSession();

    $this->get("/checkout/{$order->number}/return?pid=wrong-id-0000000000")->assertNotFound();
    $this->get("/checkout/{$order->number}/return?pid=".PT_ID)->assertRedirect(route('checkout.success', $order));
});

it('shows the right payment screen for each state', function (string $providerState, string $screen, ?string $reason) {
    fakePaytech($providerState);
    placeOrder($this);
    $order = Order::first();

    $this->get("/checkout/{$order->number}/return?pid=".PT_ID)
        ->assertRedirect(route('checkout.payment', $order));

    $this->get(route('checkout.payment', $order))->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('checkout/payment')
            ->where('payment.state', $screen)
            ->where('payment.reason', $reason));

    // До оплаты страница «спасибо» не показывается.
    $this->get(route('checkout.success', $order))->assertRedirect(route('checkout.payment', $order));
})->with([
    'declined' => ['DECLINED', 'failed', 'declined'],
    'cancelled' => ['CANCELLED', 'failed', 'cancelled'],
    'bank still thinking' => ['PENDING', 'processing', null],
    'left the payment page' => ['CHECKOUT', 'awaiting', null],
]);

it('retries a failed payment with a fresh pay.tech session', function () {
    fakePaytech('DECLINED');
    placeOrder($this);
    $order = Order::first();

    $this->get("/checkout/{$order->number}/return?pid=".PT_ID);
    $this->post(route('checkout.retry', $order))->assertRedirect(PT_REDIRECT);

    expect($order->payments()->count())->toBe(2);
});

it('keeps the order and shows the error screen when pay.tech is down', function () {
    Http::fake(['*' => Http::response(['status' => 500], 500)]);

    [, $response] = placeOrder($this);
    $order = Order::first();

    $response->assertRedirect(route('checkout.payment', $order));
    $this->get(route('checkout.payment', $order))
        ->assertInertia(fn (Assert $page) => $page->where('payment.state', 'error')->where('payment.canRetry', true));
});

it('sends the staging IP in consumer and customer when test mode is on', function () {
    config(['velour.payments.paytech.test_mode' => true, 'velour.payments.paytech.test_ip' => '195.158.91.221']);
    fakePaytech();

    placeOrder($this);

    Http::assertSent(fn (HttpRequest $request) => $request->method() === 'POST'
        && $request['consumer'] === ['ip' => '195.158.91.221']
        && $request['customer']['ip'] === '195.158.91.221');
});

it('sends the real customer IP and no consumer block outside test mode', function () {
    fakePaytech();

    placeOrder($this);

    Http::assertSent(fn (HttpRequest $request) => $request->method() === 'POST'
        && ! isset($request['consumer'])
        && $request['customer']['ip'] === '127.0.0.1');
});
