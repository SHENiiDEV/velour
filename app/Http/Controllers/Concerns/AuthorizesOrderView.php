<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Order;
use Illuminate\Http\Request;

trait AuthorizesOrderView
{
    /** Владелец, админ — или гость с номером заказа в текущей сессии. Иначе 404, чтобы не светить номера. */
    protected function authorizeView(Request $request, Order $order): void
    {
        if ($request->session()->get('order.recent') === $order->number) {
            return;
        }

        abort_unless($request->user() && $request->user()->can('view', $order), 404);
    }
}
