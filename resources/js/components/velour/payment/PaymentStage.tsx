import type { PropsWithChildren, ReactNode } from 'react';

export type SealTone = 'processing' | 'sealed' | 'open' | 'broken' | 'muted';

interface PaymentStageProps {
    tone: SealTone;
    /** Маленькая строка над заголовком: номер заказа, статус. */
    kicker?: ReactNode;
    title: ReactNode;
    lede?: ReactNode;
    /** Кнопки и ссылки под текстом. */
    actions?: ReactNode;
}

/** Цвет света за печатью — по настроению экрана. */
const LIGHT: Record<SealTone, [string, string]> = {
    processing: ['bg-gold/10', 'bg-rose/15'],
    sealed: ['bg-gold/15', 'bg-wine/25'],
    open: ['bg-gold/8', 'bg-rose/10'],
    broken: ['bg-wine/35', 'bg-rose/10'],
    muted: ['bg-ivory/5', 'bg-wine/15'],
};

/**
 * Общая сцена экранов оплаты (processing / success / failed / error):
 * тихий регистр, но с одним кинематографичным жестом — печатью в жидком свете.
 */
export default function PaymentStage({ tone, kicker, title, lede, actions, children }: PropsWithChildren<PaymentStageProps>) {
    const [a, b] = LIGHT[tone];

    return (
        <section className="relative isolate flex min-h-[92vh] items-center overflow-hidden px-[6vw] pt-32 pb-24 md:pt-40">
            <div aria-hidden className="absolute inset-0 -z-10">
                <div className={`pay-light top-[12%] left-[18%] h-[28rem] w-[28rem] ${a}`} />
                <div className={`pay-light right-[12%] bottom-[8%] h-[24rem] w-[24rem] ${b}`} />
            </div>
            <div className="film-grain" aria-hidden />
            <div className="vignette" aria-hidden />

            <div className="relative mx-auto grid w-full max-w-6xl items-center gap-14 md:grid-cols-[auto_1fr] md:gap-20">
                <Seal tone={tone} />

                <div className="stagger max-w-2xl">
                    {kicker && (
                        <p style={{ ['--i' as string]: 0 }} className="text-mute font-sans text-sm font-light">
                            {kicker}
                        </p>
                    )}
                    <h1
                        style={{ ['--i' as string]: 1 }}
                        className="font-display text-ivory mt-5 text-5xl leading-[0.95] font-light tracking-tight text-balance md:text-7xl"
                    >
                        {title}
                    </h1>
                    {lede && (
                        <p
                            style={{ ['--i' as string]: 2 }}
                            className="text-ivory/75 mt-7 max-w-xl font-sans text-base leading-relaxed font-light md:text-lg"
                        >
                            {lede}
                        </p>
                    )}
                    {actions && (
                        <div style={{ ['--i' as string]: 3 }} className="mt-10 flex flex-wrap items-center gap-x-8 gap-y-5">
                            {actions}
                        </div>
                    )}
                    {children && <div style={{ ['--i' as string]: 4 }}>{children}</div>}
                </div>
            </div>
        </section>
    );
}

/** Печать: орбита (ждём), замкнутое кольцо (оплачено), разрыв (отказ), пунктир (ошибка). */
export function Seal({ tone, size = 'md' }: { tone: SealTone; size?: 'sm' | 'md' }) {
    const gold = 'var(--color-gold)';
    const scale = size === 'sm' ? 'scale-[0.42] -m-11' : 'mx-auto md:mx-0';

    return (
        <div className={`pay-seal shrink-0 ${scale}`} role="img" aria-hidden>
            {(tone === 'processing' || tone === 'open') && <div className="pay-seal__glow" />}
            {tone === 'sealed' && <div className="pay-seal__glow" style={{ animationDuration: '6s' }} />}

            <svg viewBox="0 0 120 120" fill="none">
                {/* Внешняя тонкая линия — всегда */}
                <circle cx="60" cy="60" r="56" stroke="currentColor" className="text-ivory/10" strokeWidth="0.6" />

                {tone === 'processing' && (
                    <>
                        <circle cx="60" cy="60" r="48" stroke="currentColor" className="text-ivory/12" strokeWidth="1" />
                        <g className="pay-seal__orbit">
                            <circle cx="60" cy="60" r="48" stroke={gold} strokeWidth="1.4" strokeLinecap="round" strokeDasharray="62 240" />
                            <circle cx="108" cy="60" r="2.2" fill="var(--color-gold-2)" />
                        </g>
                    </>
                )}

                {tone === 'sealed' && (
                    <>
                        <circle className="pay-seal__draw" cx="60" cy="60" r="48" stroke={gold} strokeWidth="1.4" transform="rotate(-90 60 60)" />
                        <g className="pay-seal__mark">
                            <circle cx="60" cy="60" r="38" fill="var(--color-wine)" fillOpacity="0.55" />
                            <circle cx="60" cy="60" r="38" stroke="var(--color-gold-2)" strokeOpacity="0.35" strokeWidth="0.6" />
                            <text
                                x="60"
                                y="61"
                                textAnchor="middle"
                                dominantBaseline="middle"
                                fill="var(--color-gold-2)"
                                style={{ fontFamily: 'var(--font-display)', fontSize: 40, fontWeight: 300 }}
                            >
                                V
                            </text>
                        </g>
                    </>
                )}

                {tone === 'open' && (
                    <circle
                        cx="60"
                        cy="60"
                        r="48"
                        stroke={gold}
                        strokeOpacity="0.8"
                        strokeWidth="1.2"
                        strokeDasharray="250 52"
                        strokeLinecap="round"
                        transform="rotate(-62 60 60)"
                    />
                )}

                {tone === 'broken' && (
                    <>
                        <path
                            d="M 74 13.9 A 48 48 0 1 1 46 13.9"
                            stroke="var(--color-rose)"
                            strokeOpacity="0.75"
                            strokeWidth="1.2"
                            strokeLinecap="round"
                        />
                        <path d="M 52 38 L 68 82" stroke="var(--color-rose)" strokeOpacity="0.45" strokeWidth="0.8" strokeLinecap="round" />
                    </>
                )}

                {tone === 'muted' && (
                    <circle
                        cx="60"
                        cy="60"
                        r="48"
                        stroke="currentColor"
                        className="text-mute"
                        strokeOpacity="0.6"
                        strokeWidth="1"
                        strokeDasharray="2 7"
                        strokeLinecap="round"
                    />
                )}
            </svg>
        </div>
    );
}

/** Сводка заказа одной строкой: номер · сумма · позиции. */
export function OrderLine({ number, total, items }: { number: string; total: string; items?: number }) {
    return (
        <span>
            Order <span className="text-ivory">{number}</span>
            <span className="text-gold/60 mx-2.5">·</span>
            <span className="text-ivory">{total}</span>
            {items !== undefined && (
                <>
                    <span className="text-gold/60 mx-2.5">·</span>
                    {items} {items === 1 ? 'piece' : 'pieces'}
                </>
            )}
        </span>
    );
}
