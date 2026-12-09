import { useState } from 'react';
import PortalLayout from '@/Layouts/PortalLayout';
import { Alert, Button, Mono } from '@/Components/ui';
import { api, apiError } from '@/lib/api';
import { Money } from '@/types';

/** Local stand-in for Roxmint's hosted checkout (ROXMINT_MODE=fake). */
export default function RoxmintSimulator({ attempt, amount, reference }: { attempt: string; amount: Money; reference: string }) {
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const settle = async (outcome: 'SUCCESS' | 'FAILED' | 'EXPIRED') => {
        setBusy(true);
        try {
            const { data } = await api.post('/web/recharges/roxmint-simulate', { attempt, outcome });
            window.location.assign(data.return_url);
        } catch (e) {
            setError(apiError(e).message);
            setBusy(false);
        }
    };

    return (
        <PortalLayout title="Test UPI payment">
            <div className="mx-auto max-w-md space-y-4 rounded-ee border border-ee-border bg-ee-surface p-6">
                <Alert tone="amber">Local simulator (<Mono>ROXMINT_MODE=fake</Mono>). No real money moves. The wallet is credited only after the server reads the attempt's status.</Alert>
                <p className="text-sm">Pay <span className="font-display text-lg font-semibold">{amount.formatted}</span></p>
                <p className="text-xs text-ee-muted">Reference <Mono>{reference}</Mono></p>
                {error && <Alert tone="rose">{error}</Alert>}
                <div className="flex flex-wrap gap-2">
                    <Button loading={busy} onClick={() => settle('SUCCESS')}>Pay</Button>
                    <Button variant="danger" disabled={busy} onClick={() => settle('FAILED')}>Fail</Button>
                    <Button variant="ghost" disabled={busy} onClick={() => settle('EXPIRED')}>Let it expire</Button>
                </div>
            </div>
        </PortalLayout>
    );
}
