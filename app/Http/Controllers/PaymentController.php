<?php

namespace App\Http\Controllers;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Http\Controllers\Concerns\AuthorizesOrderView;
use App\Models\Order;
use App\Models\Payment;
use App\Services\Payments\PaymentException;
use App\Services\Payments\PaymentManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Всё, что между «Place order» и «оплачено»: возврат с платёжной страницы,
 * экран статуса (processing / failed / error) и повторная попытка оплаты.
 */
class PaymentController extends Controller
{
    use AuthorizesOrderView;

    public function __construct(protected PaymentManager $payments) {}

    /** Уйти на платёжную страницу провайдера (первая попытка или повтор). */
    public static function redirectToProvider(PaymentManager $payments, Order $order): SymfonyResponse
    {
        try {
            $intent = $payments->driver()->initiate($order);
        } catch (PaymentException $e) {
            report($e);

            return redirect()->route('checkout.payment', $order)->with('payment_error', true);
        }

        $external = parse_url($intent->redirectUrl, PHP_URL_HOST) !== parse_url(config('app.url'), PHP_URL_HOST);

        // Чужой домен: обычный 302 Inertia «съест», нужен Inertia::location().
        return $external ? Inertia::location($intent->redirectUrl) : redirect()->to($intent->redirectUrl);
    }

    /**
     * returnUrl провайдера. Если сессия потерялась (другой браузер, истекла),
     * пускаем по id платежа провайдера — его знает только тот, кто прошёл оплату.
     */
    public function return(Request $request, Order $order): RedirectResponse
    {
        $ref = (string) $request->query('pid', '');
        $payment = $ref !== '' && strlen($ref) >= 16
            ? $order->payments()->where('provider_ref', $ref)->latest('id')->first()
            : null;

        if ($payment) {
            $request->session()->put('order.recent', $order->number);
        } else {
            $this->authorizeView($request, $order);
            $payment = $this->latestPayment($order);
        }

        if ($payment) {
            $this->payments->driver($payment->provider)->refresh($payment);
        }

        return $order->refresh()->status === OrderStatus::Pending || $order->status === OrderStatus::Cancelled
            ? redirect()->route('checkout.payment', $order)
            : redirect()->route('checkout.success', $order);
    }

    /** Экран статуса оплаты. Фронт перезапрашивает его, пока state = processing. */
    public function show(Request $request, Order $order): Response|RedirectResponse
    {
        $this->authorizeView($request, $order);

        $payment = $this->latestPayment($order);

        if ($payment && $payment->status === PaymentStatus::Pending) {
            $payment = $this->payments->driver($payment->provider)->refresh($payment);
            $order->refresh();
        }

        if (! in_array($order->status, [OrderStatus::Pending, OrderStatus::Cancelled], true)) {
            return redirect()->route('checkout.success', $order);
        }

        return Inertia::render('checkout/payment', [
            'order' => [
                'number' => $order->number,
                'email' => $order->email,
                'currency' => $order->currency,
                'totalCents' => $order->total_cents,
                'itemCount' => (int) $order->items()->sum('qty'),
            ],
            'payment' => $this->state($request, $order, $payment),
        ]);
    }

    /** Повторить оплату того же заказа (заказ и резерв стока не пересоздаются). */
    public function retry(Request $request, Order $order): SymfonyResponse
    {
        $this->authorizeView($request, $order);

        if ($order->status !== OrderStatus::Pending) {
            return redirect()->route($order->status === OrderStatus::Cancelled ? 'checkout.payment' : 'checkout.success', $order);
        }

        $latest = $this->latestPayment($order);
        if ($latest && $latest->status === PaymentStatus::Succeeded) {
            return redirect()->route('checkout.payment', $order); // уже оплачено, ждём сверки — второй раз не списываем
        }

        return static::redirectToProvider($this->payments, $order);
    }

    protected function latestPayment(Order $order): ?Payment
    {
        return $order->payments()->latest('id')->first();
    }

    /**
     * @return array{state:string, reason:?string, canRetry:bool}
     *                                                            state: processing | awaiting | failed | error | review | closed
     */
    protected function state(Request $request, Order $order, ?Payment $payment): array
    {
        if ($order->status === OrderStatus::Cancelled) {
            return ['state' => 'closed', 'reason' => null, 'canRetry' => false];
        }

        if ($request->session()->get('payment_error') || ! $payment) {
            return ['state' => 'error', 'reason' => null, 'canRetry' => true];
        }

        $providerState = strtoupper((string) ($payment->payload['state'] ?? ''));

        return match ($payment->status) {
            // Деньги пришли, но сумма не сошлась — разбирается человек, повторно не платить.
            PaymentStatus::Succeeded => ['state' => 'review', 'reason' => null, 'canRetry' => false],
            PaymentStatus::Failed => [
                'state' => 'failed',
                'reason' => $providerState === 'CANCELLED' ? 'cancelled' : 'declined',
                'canRetry' => true,
            ],
            PaymentStatus::Refunded => ['state' => 'closed', 'reason' => null, 'canRetry' => false],
            // CHECKOUT — покупатель ушёл со страницы оплаты, не заплатив.
            default => $providerState === 'CHECKOUT' || $providerState === ''
                ? ['state' => 'awaiting', 'reason' => null, 'canRetry' => true]
                : ['state' => 'processing', 'reason' => null, 'canRetry' => false],
        };
    }
}
