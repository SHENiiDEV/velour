import { Seal } from '@/components/velour/payment/PaymentStage';

/**
 * Вуаль на время перехода к платёжной странице провайдера (обычно 1–2 секунды):
 * вместо застывшей кнопки — спокойный экран, который объясняет, что происходит.
 */
export default function PaymentVeil({ label = 'Opening the secure payment page' }: { label?: string }) {
    return (
        <div
            className="pay-veil bg-void/92 fixed inset-0 z-[90] flex flex-col items-center justify-center gap-10 backdrop-blur-md"
            role="status"
            aria-live="polite"
        >
            <div className="film-grain" aria-hidden />
            <Seal tone="processing" />
            <div className="text-center">
                <p className="font-display text-ivory text-3xl font-light md:text-4xl">{label}</p>
                <p className="text-mute mt-3 font-sans text-sm font-light">
                    Card details are entered on our payment partner’s secure page — never on ours.
                </p>
            </div>
        </div>
    );
}
