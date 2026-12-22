import PaymentStage, { OrderLine } from '@/components/velour/payment/PaymentStage';
import VelourLayout from '@/layouts/velour-layout';
import { money } from '@/lib/money';
import type { OrderSummary } from '@/types/catalog';
import { Link } from '@inertiajs/react';

export default function CheckoutSuccess({ order }: { order: OrderSummary }) {
    const paid = order.status !== 'pending';
    const total = money(order.totalCents, order.currency);

    return (
        <VelourLayout title={paid ? 'Order confirmed — VELOUR' : 'Order received — VELOUR'}>
            <PaymentStage
                tone={paid ? 'sealed' : 'open'}
                kicker={<OrderLine number={order.number} total={total} />}
                title={paid ? 'Sealed, and on its way.' : 'Quietly received.'}
                lede={
                    <>
                        {paid ? 'Your payment is confirmed. ' : 'Your order is saved and awaits payment. '}A confirmation with your invoice is on its
                        way to <span className="text-ivory">{order.email}</span>
                        {order.isDiscreetPackaging ? ', and your pieces will leave in a plain, unbranded parcel.' : '.'}
                    </>
                }
                actions={
                    <>
                        <Link href="/catalog" data-magnetic className="btn-gold px-9 py-4 font-sans text-sm tracking-wide">
                            Return to the collection
                        </Link>
                        <a
                            href={`/order/${order.number}/invoice`}
                            target="_blank"
                            rel="noreferrer"
                            className="text-mute decoration-ivory/20 hover:text-ivory font-sans text-sm font-light underline underline-offset-8 transition-colors"
                        >
                            Download the invoice (PDF)
                        </a>
                    </>
                }
            >
                <div className="border-ivory/10 bg-surface/40 mt-14 rounded-sm border backdrop-blur-md">
                    <ul className="divide-ivory/8 divide-y px-6 md:px-8">
                        {order.items.map((it, i) => (
                            <li key={i} className="flex items-baseline justify-between gap-6 py-4 font-sans text-sm font-light">
                                <span className="text-ivory">
                                    {it.name}
                                    <span className="text-mute">
                                        {it.variant ? ` · ${it.variant}` : ''} · × {it.qty}
                                    </span>
                                </span>
                                <span className="font-display text-ivory shrink-0 text-lg">{money(it.totalCents, order.currency)}</span>
                            </li>
                        ))}
                    </ul>

                    <div className="border-ivory/10 flex items-baseline justify-between border-t px-6 py-5 md:px-8">
                        <span className="font-display text-ivory text-2xl font-light">Total</span>
                        <span className="font-display text-gold-2 text-3xl">{total}</span>
                    </div>

                    <dl className="border-ivory/10 grid gap-x-8 gap-y-4 border-t px-6 py-6 font-sans text-sm font-light sm:grid-cols-3 md:px-8">
                        <div>
                            <dt className="text-mute">Status</dt>
                            <dd className="text-ivory mt-1">{order.statusLabel}</dd>
                        </div>
                        <div>
                            <dt className="text-mute">Parcel</dt>
                            <dd className="text-ivory mt-1">{order.isDiscreetPackaging ? 'Plain, unbranded box' : 'Standard parcel'}</dd>
                        </div>
                        {order.statementDescriptor && (
                            <div>
                                <dt className="text-mute">On your statement</dt>
                                <dd className="text-gold-2 mt-1">{order.statementDescriptor}</dd>
                            </div>
                        )}
                    </dl>
                </div>
            </PaymentStage>
        </VelourLayout>
    );
}
