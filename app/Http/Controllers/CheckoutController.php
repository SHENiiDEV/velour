<?php

namespace App\Http\Controllers;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Http\Controllers\Concerns\AuthorizesOrderView;
use App\Http\Requests\StoreOrderRequest;
use App\Http\Resources\CartResource;
use App\Models\Order;
use App\Services\CartService;
use App\Services\CheckoutService;
use App\Services\InvoiceService;
use App\Services\Payments\PaymentManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class CheckoutController extends Controller
{
    use AuthorizesOrderView;

    public function __construct(
        protected CartService $carts,
        protected CheckoutService $checkout,
        protected PaymentManager $payments,
    ) {}

    public function index(): Response|RedirectResponse
    {
        $cart = $this->carts->current();

        if (! $cart || $cart->items->isEmpty()) {
            return redirect()->route('cart.index');
        }

        $cart->load('items.variant.product.media');

        return Inertia::render('checkout/index', [
            'cart' => new CartResource($cart),
            'privacy' => [
                'discreetPackagingDefault' => (bool) config('velour.discreet_packaging_default'),
                'statementDescriptor' => config('velour.statement_descriptor'),
            ],
        ]);
    }

    public function store(StoreOrderRequest $request): RedirectResponse|SymfonyResponse
    {
        $cart = $this->carts->current();

        if (! $cart || $cart->items->isEmpty()) {
            return redirect()->route('cart.index');
        }

        $order = $this->checkout->place($cart, $request->orderData());

        // Гостю кладём номер заказа в сессию — по нему покажем страницы оплаты и успеха.
        $request->session()->put('order.recent', $order->number);

        // Если провайдер недоступен — заказ уже сохранён, покупатель попадёт на экран
        // «оплата не началась» с кнопкой повтора.
        return PaymentController::redirectToProvider($this->payments, $order);
    }

    public function success(Request $request, Order $order): Response|RedirectResponse
    {
        $this->authorizeView($request, $order);

        // Онлайн-оплата ещё не подтверждена — показываем экран статуса, а не «спасибо».
        if ($order->status === OrderStatus::Pending
            && $order->payments()->where('provider', '!=', 'manual')->exists()
            && ! $order->payments()->where('status', PaymentStatus::Succeeded)->exists()) {
            return redirect()->route('checkout.payment', $order);
        }

        $order->load('items');

        return Inertia::render('checkout/success', [
            'order' => [
                'number' => $order->number,
                'status' => $order->status->value,
                'statusLabel' => $order->status->label(),
                'email' => $order->email,
                'currency' => $order->currency,
                'totalCents' => $order->total_cents,
                'isDiscreetPackaging' => $order->is_discreet_packaging,
                'statementDescriptor' => $order->statement_descriptor,
                'items' => $order->items->map(fn ($item) => [
                    'name' => $item->product_name_snapshot,
                    'variant' => $item->variant_name_snapshot,
                    'qty' => $item->qty,
                    'totalCents' => $item->total_cents,
                ]),
            ],
        ]);
    }

    /** Скачивание темного PDF-инвойса */
    public function invoice(Request $request, Order $order, InvoiceService $invoices): \Illuminate\Http\Response
    {
        $this->authorizeView($request, $order);

        return $invoices->download($order);
    }
}
