<?php

namespace App\Services\Payments;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Mail\OrderConfirmationMail;
use App\Models\Order;
use App\Models\Payment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Применяет статус провайдера к платежу и заказу. Общая точка для webhook,
 * возврата покупателя (returnUrl) и ручной сверки — поэтому идемпотентна:
 * повторный COMPLETED не шлёт второе письмо и не трогает уже оплаченный заказ.
 *
 * Состояния pay.tech: CHECKOUT, PENDING, AUTHORIZED, AWAITING_APPROVAL — в процессе;
 * COMPLETED — оплачено; DECLINED, CANCELLED — не прошло.
 */
class PaymentSettlement
{
    protected const IN_PROGRESS = ['CHECKOUT', 'PENDING', 'AUTHORIZED', 'AWAITING_APPROVAL'];

    protected const FAILED = ['DECLINED', 'CANCELLED'];

    /** @param  array<string, mixed>  $result  объект result из ответа API / тело webhook */
    public function apply(Payment $payment, array $result): Payment
    {
        $state = strtoupper((string) ($result['state'] ?? ''));

        $paidNow = DB::transaction(function () use ($payment, $result, $state) {
            /** @var Payment $locked */
            $locked = Payment::query()->whereKey($payment->getKey())->lockForUpdate()->firstOrFail();
            $order = Order::query()->whereKey($locked->order_id)->lockForUpdate()->firstOrFail();

            $locked->payload = $this->mergePayload($locked->payload ?? [], $result);
            $locked->provider_ref ??= $result['id'] ?? null;

            // Уже зачислено — дальше статусы «в процессе» и «отказ» не откатывают оплату.
            if ($locked->status === PaymentStatus::Succeeded || $locked->status === PaymentStatus::Refunded) {
                $locked->save();

                return false;
            }

            $paidNow = false;

            if ($state === 'COMPLETED') {
                $locked->status = PaymentStatus::Succeeded;

                if (! $this->amountMatches($order, $result)) {
                    // Деньги пришли, но не та сумма/валюта — заказ не отмечаем оплаченным, нужен человек.
                    $locked->payload = array_merge($locked->payload, ['amount_mismatch' => true]);
                    Log::critical('Payment amount/currency mismatch', [
                        'order' => $order->number,
                        'expected' => [$order->total_cents / 100, $order->currency],
                        'received' => [$result['amount'] ?? null, $result['currency'] ?? null, $result['customerAmount'] ?? null, $result['customerCurrency'] ?? null],
                    ]);
                } elseif ($order->status === OrderStatus::Pending) {
                    $order->markPaid();
                    $paidNow = true;
                } elseif ($order->status === OrderStatus::Cancelled) {
                    Log::critical('Payment completed for a cancelled order — refund needed', ['order' => $order->number]);
                }
            } elseif (in_array($state, self::FAILED, true)) {
                $locked->status = PaymentStatus::Failed;
            } elseif (in_array($state, self::IN_PROGRESS, true)) {
                $locked->status = PaymentStatus::Pending;
            }

            $locked->save();
            $payment->setRawAttributes($locked->getAttributes(), true);

            return $paidNow;
        });

        if ($paidNow) {
            $this->sendConfirmation($payment->order()->first());
        }

        return $payment;
    }

    /** Возврат (REFUND) по ранее зачисленному платежу. */
    public function applyRefund(Payment $parent, array $result): void
    {
        if (strtoupper((string) ($result['state'] ?? '')) !== 'COMPLETED') {
            return;
        }

        DB::transaction(function () use ($parent, $result) {
            $locked = Payment::query()->whereKey($parent->getKey())->lockForUpdate()->firstOrFail();
            $refundCents = (int) round(((float) ($result['amount'] ?? 0)) * 100);
            $refunds = array_values(array_filter(
                (array) ($locked->payload['refunds'] ?? []),
                fn ($r) => ($r['id'] ?? null) !== ($result['id'] ?? null)
            ));
            $refunds[] = ['id' => $result['id'] ?? null, 'amount_cents' => $refundCents, 'at' => now()->toIso8601String()];

            $locked->payload = array_merge($locked->payload ?? [], ['refunds' => $refunds]);

            if (array_sum(array_column($refunds, 'amount_cents')) >= $locked->amount_cents) {
                $locked->status = PaymentStatus::Refunded;
                Order::whereKey($locked->order_id)
                    ->whereNotIn('status', [OrderStatus::Refunded->value])
                    ->update(['status' => OrderStatus::Refunded->value]);
            }

            $locked->save();
        });
    }

    /** Сумма и валюта совпадают с заказом (с учётом конвертации на стороне провайдера). */
    protected function amountMatches(Order $order, array $result): bool
    {
        $pairs = [[$result['amount'] ?? null, $result['currency'] ?? null]];
        if (isset($result['customerAmount'], $result['customerCurrency'])) {
            $pairs[] = [$result['customerAmount'], $result['customerCurrency']];
        }

        foreach ($pairs as [$amount, $currency]) {
            if ($amount !== null && strtoupper((string) $currency) === strtoupper($order->currency)
                && (int) round(((float) $amount) * 100) >= $order->total_cents) {
                return true;
            }
        }

        return false;
    }

    /** Храним только то, что нужно для поддержки и сверки. Никаких токенов карт. */
    protected function mergePayload(array $payload, array $result): array
    {
        $details = (array) ($result['paymentMethodDetails'] ?? []);
        $event = array_filter([
            'at' => now()->toIso8601String(),
            'id' => $result['id'] ?? null,
            'state' => $result['state'] ?? null,
            'paymentType' => $result['paymentType'] ?? null,
            'paymentMethod' => $result['paymentMethod'] ?? null,
            'amount' => $result['amount'] ?? null,
            'currency' => $result['currency'] ?? null,
            'customerAmount' => $result['customerAmount'] ?? null,
            'customerCurrency' => $result['customerCurrency'] ?? null,
            'errorCode' => $result['errorCode'] ?? null,
            'errorMessage' => $result['errorMessage'] ?? null,
            'externalResultCode' => $result['externalResultCode'] ?? null,
            'cardBrand' => $details['cardBrand'] ?? null,
            'maskedAccount' => $details['customerAccountNumber'] ?? null,
        ], fn ($v) => $v !== null);

        $events = array_slice([...((array) ($payload['events'] ?? [])), $event], -20);

        return array_merge($payload, [
            'state' => $event['state'] ?? ($payload['state'] ?? null),
            'errorCode' => $event['errorCode'] ?? null,
            'errorMessage' => $event['errorMessage'] ?? null,
            'events' => $events,
        ]);
    }

    protected function sendConfirmation(?Order $order): void
    {
        if (! $order) {
            return;
        }

        try {
            Mail::to($order->email)->queue(new OrderConfirmationMail($order));
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
