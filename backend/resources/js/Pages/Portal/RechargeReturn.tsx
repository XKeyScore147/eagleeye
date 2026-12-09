import { Link } from '@inertiajs/react';
import { CheckCircle2, Clock, Loader2, XCircle } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import PortalLayout from '@/Layouts/PortalLayout';
import { Alert, Button, LinkButton, Mono } from '@/Components/ui';
import { api, apiError } from '@/lib/api';
import { Money } from '@/types';

type State = 'pending' | 'credited' | 'failed' | 'expired';
type Recharge = { id: number; receipt: string; amount: Money; state: State };

/**
 * Where Roxmint sends the customer after UPI checkout. The redirect itself proves nothing:
 * this page asks the EagleEye backend, which reads the authenticated status from Roxmint.
 */
export default function RechargeReturn({ recharge }: { recharge: Recharge | null }) {
    const [state, setState] = useState<State>(recharge?.state ?? 'pending');
    const [checkoutUrl, setCheckoutUrl] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [slow, setSlow] = useState(false);
    const tries = useRef(0);

    useEffect(() => {
        if (!recharge || state !== 'pending') return;
        let stop = false;
        let timer: ReturnType<typeof setTimeout>;
        const tick = async () => {
            tries.current += 1;
            try {
                const { data } = await api.get(`/web/recharges/${recharge.id}/status`);
                if (stop) return;
                setState(data.data.state);
                setCheckoutUrl(data.data.checkout_url ?? null);
                setError(null);
            } catch (e) {
                if (!stop) setError(apiError(e).message);
            }
            if (tries.current >= 20) setSlow(true);
            // Every 3 s for the first minute, then every 15 s (the server also reconciles every 5 minutes).
            if (!stop) timer = setTimeout(tick, tries.current < 20 ? 3000 : 15000);
        };
        tick();
        return () => { stop = true; clearTimeout(timer); };
    }, [recharge?.id, state]);

    if (!recharge) {
        return (
            <PortalLayout title="Recharge">
                <Alert tone="amber">We couldn't find a UPI recharge on your account. If money left your account, it will show in your wallet once confirmed.</Alert>
                <div className="mt-4"><LinkButton href="/wallet">Go to wallet</LinkButton></div>
            </PortalLayout>
        );
    }

    const view = {
        pending: { icon: <Loader2 className="size-10 animate-spin text-ee-cyan" />, title: 'Confirming your payment…', text: 'This usually takes a few seconds. You can leave this page: your wallet is credited automatically once the payment is confirmed.' },
        credited: { icon: <CheckCircle2 className="size-10 text-ee-green" />, title: `${recharge.amount.formatted} added to your wallet`, text: 'Your payment is confirmed and the credit is ready to use.' },
        failed: { icon: <XCircle className="size-10 text-ee-rose" />, title: 'Payment failed', text: 'No money was added. If money left your bank account, it is usually returned by your bank, or credited here if the payment completes late.' },
        expired: { icon: <Clock className="size-10 text-ee-amber" />, title: 'Payment page expired', text: 'No money was added. If you did pay, we keep checking and will credit your wallet once Roxmint confirms it. Do not pay the same request twice; start a new recharge instead.' },
    }[state];

    return (
        <PortalLayout title="Recharge">
            <div className="mx-auto max-w-md rounded-ee border border-ee-border bg-ee-surface p-8 text-center" aria-live="polite">
                <div className="flex justify-center">{view.icon}</div>
                <h1 className="mt-4 font-display text-xl font-semibold">{view.title}</h1>
                <p className="mt-2 text-sm text-ee-muted">{view.text}</p>
                <p className="mt-4 text-xs text-ee-faint">Recharge <Mono>{recharge.receipt}</Mono> · {recharge.amount.formatted}</p>
                {error && <div className="mt-4 text-left"><Alert tone="rose">{error}</Alert></div>}
                {state === 'pending' && slow && <div className="mt-4 text-left"><Alert tone="amber">Still waiting for confirmation from the payment service. We'll keep checking in the background.</Alert></div>}
                <div className="mt-6 flex flex-wrap justify-center gap-2">
                    {state === 'pending' && checkoutUrl && <Button variant="secondary" onClick={() => window.location.assign(checkoutUrl)}>Back to payment page</Button>}
                    {state === 'credited' && <Link href={`/wallet/receipts/${recharge.id}`} className="inline-flex items-center px-3 text-sm text-ee-cyan hover:underline">View receipt</Link>}
                    <LinkButton href="/wallet" variant={state === 'credited' ? 'primary' : 'ghost'}>Go to wallet</LinkButton>
                </div>
            </div>
        </PortalLayout>
    );
}
