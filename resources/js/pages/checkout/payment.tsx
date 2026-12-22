import PaymentStage, { OrderLine, type SealTone } from '@/components/velour/payment/PaymentStage';
import PaymentVeil from '@/components/velour/payment/PaymentVeil';
import VelourLayout from '@/layouts/velour-layout';
import { money } from '@/lib/money';
import type { SharedProps } from '@/types/velour';
import { Link, router, useForm, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';

type PaymentState = 'processing' | 'awaiting' | 'failed' | 'error' | 'review' | 'closed';

interface Props {
    order: { number: string; email: string; currency: string; totalCents: number; itemCount: number };
    payment: { state: PaymentState; reason: 'declined' | 'cancelled' | null; canRetry: boolean };
}

/** Сколько ждём подтверждения на экране, прежде чем сказать «пришлём письмо». */
const POLL_EVERY_MS = 3000;
const POLL_FOR_MS = 120_000;

export default function CheckoutPayment({ order, payment }: Props) {
    const { company } = usePage<SharedProps>().props;
    const retry = useForm({});
    const [patienceRanOut, setPatienceRanOut] = useState(false);

    // Пока банк думает — тихо переспрашиваем сервер. Когда оплата пройдёт,
    // сервер сам перенаправит на страницу успеха.
    useEffect(() => {
        if (payment.state !== 'processing') return;

        const started = Date.now();
        const timer = window.setInterval(() => {
            if (Date.now() - started > POLL_FOR_MS) {
                window.clearInterval(timer);
                setPatienceRanOut(true);
                return;
            }
            router.reload({ only: ['payment'] });
        }, POLL_EVERY_MS);

        return () => window.clearInterval(timer);
    }, [payment.state]);

    const total = money(order.totalCents, order.currency);
    const pay = () => retry.post(`/checkout/${order.number}/payment`);
    const contact = company.email ? (
        <a
            href={`mailto:${company.email}?subject=Order%20${order.number}`}
            className="text-gold-2 decoration-gold/40 hover:decoration-gold-2 underline underline-offset-4"
        >
            {company.email}
        </a>
    ) : (
        'our concierge'
    );

    const copy = screen(payment, order.email, patienceRanOut);

    const retryButton = payment.canRetry && (
        <button type="button" onClick={pay} disabled={retry.processing} data-magnetic className="btn-gold px-9 py-4 font-sans text-sm tracking-wide">
            {copy.cta}
        </button>
    );

    return (
        <VelourLayout title={`${copy.tab} — VELOUR`}>
            <PaymentStage
                tone={copy.tone}
                kicker={<OrderLine number={order.number} total={total} items={order.itemCount} />}
                title={copy.title}
                lede={copy.lede}
                actions={
                    <>
                        {retryButton}
                        {payment.state === 'processing' && patienceRanOut && (
                            <button
                                type="button"
                                onClick={() => router.reload({ only: ['payment'] })}
                                className="btn-gold px-9 py-4 font-sans text-sm tracking-wide"
                            >
                                Check again
                            </button>
                        )}
                        {(payment.state === 'closed' || payment.state === 'review') && (
                            <Link href="/catalog" className="btn-gold px-9 py-4 font-sans text-sm tracking-wide">
                                Back to the collection
                            </Link>
                        )}
                        {payment.canRetry && (
                            <Link
                                href="/cart"
                                className="text-mute decoration-ivory/20 hover:text-ivory font-sans text-sm font-light underline underline-offset-8 transition-colors"
                            >
                                Review the order
                            </Link>
                        )}
                    </>
                }
            >
                <div className="border-ivory/10 text-mute mt-14 max-w-xl border-t pt-6 font-sans text-sm leading-relaxed font-light">
                    {payment.state === 'processing' ? (
                        <p className="flex items-center gap-3">
                            <span className="relative flex h-1.5 w-1.5">
                                <span className="bg-gold/60 absolute inset-0 animate-ping rounded-full" />
                                <span className="bg-gold relative h-1.5 w-1.5 rounded-full" />
                            </span>
                            Please keep this page open — it updates by itself.
                        </p>
                    ) : (
                        <p>
                            {payment.state === 'closed'
                                ? 'Questions about this order? Write to '
                                : 'Your pieces stay reserved while you decide. Questions? Write to '}
                            {contact} — we answer discreetly.
                        </p>
                    )}
                </div>
            </PaymentStage>

            {retry.processing && <PaymentVeil />}
        </VelourLayout>
    );
}

interface ScreenCopy {
    tone: SealTone;
    tab: string;
    title: string;
    lede: string;
    cta: string;
}

function screen(payment: Props['payment'], email: string, patienceRanOut: boolean): ScreenCopy {
    switch (payment.state) {
        case 'processing':
            return patienceRanOut
                ? {
                      tone: 'processing',
                      tab: 'Confirming payment',
                      title: 'Still in conversation with your bank.',
                      lede: `Some banks take a little longer. You don't need to wait here — the moment it's confirmed, we'll write to ${email}.`,
                      cta: '',
                  }
                : {
                      tone: 'processing',
                      tab: 'Confirming payment',
                      title: 'A moment of stillness.',
                      lede: 'Your bank is confirming the payment. This usually takes a few seconds.',
                      cta: '',
                  };
        case 'awaiting':
            return {
                tone: 'open',
                tab: 'Payment not finished',
                title: 'Left unfinished.',
                lede: 'You stepped away from the secure payment page before it was complete. Nothing has been charged — pick up exactly where you left off.',
                cta: 'Return to payment',
            };
        case 'failed':
            return payment.reason === 'cancelled'
                ? {
                      tone: 'open',
                      tab: 'Payment cancelled',
                      title: 'Paused, not lost.',
                      lede: 'The payment was cancelled and nothing has been charged. Your order is kept for you whenever you are ready.',
                      cta: 'Complete payment',
                  }
                : {
                      tone: 'broken',
                      tab: 'Payment declined',
                      title: 'The payment didn’t go through.',
                      lede: 'Your bank declined it, and nothing has been charged. Try again — another card often does it — or check with your bank that online payments are enabled.',
                      cta: 'Try again',
                  };
        case 'review':
            return {
                tone: 'sealed',
                tab: 'Payment received',
                title: 'Received. Now verifying.',
                lede: `Your payment has arrived and we're making a final check. You'll hear from us at ${email} shortly — there's no need to pay again.`,
                cta: '',
            };
        case 'closed':
            return {
                tone: 'muted',
                tab: 'Order closed',
                title: 'This order is closed.',
                lede: 'It can no longer be paid. If you still want these pieces, they are waiting in the collection.',
                cta: '',
            };
        default:
            return {
                tone: 'muted',
                tab: 'Payment unavailable',
                title: 'The payment page didn’t open.',
                lede: 'A brief interruption on our side — your order is saved and nothing has been charged. Please try again in a moment.',
                cta: 'Try again',
            };
    }
}
