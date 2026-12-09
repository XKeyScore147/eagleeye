import { Link, router } from '@inertiajs/react';
import { ArrowDownLeft, ArrowUpRight, Clock, Download, FileText, Plus } from 'lucide-react';
import { useState } from 'react';
import PortalLayout from '@/Layouts/PortalLayout';
import { Alert, Badge, Button, Card, EmptyState, Field, Input, Modal, Mono, Pagination, cx, statusTone } from '@/Components/ui';
import { api, apiError } from '@/lib/api';
import { formatDate, rupeesToPaise } from '@/lib/format';
import { LedgerRow, Money, Paginated, WalletSummary } from '@/types';

type Checkout = { recharge_id: number; provider?: 'razorpay' | 'roxmint'; checkout_url?: string | null; mode: string; key_id: string; order_id: string; amount: Money; currency: string; name: string; description: string; prefill: Record<string, string> };
type RechargeRow = { id: number; receipt: string; amount: Money; status: string; provider?: string; created_at: string; paid_at: string | null };

declare global { interface Window { Razorpay?: any } }

function loadRazorpay(): Promise<void> {
    return new Promise((resolve, reject) => {
        if (window.Razorpay) return resolve();
        const s = document.createElement('script');
        s.src = 'https://checkout.razorpay.com/v1/checkout.js';
        s.onload = () => resolve();
        s.onerror = () => reject(new Error('Could not load Razorpay Checkout.'));
        document.body.appendChild(s);
    });
}

export default function Wallet({ wallet, can_recharge, status, recharge, transactions, recharges }: {
    wallet: WalletSummary; can_recharge: boolean; status: string;
    recharge: { min: Money; max: Money; presets: Money[]; mode: string; provider?: 'razorpay' | 'roxmint' };
    transactions: Paginated<LedgerRow>; recharges: RechargeRow[];
}) {
    const [open, setOpen] = useState(false);
    const [amount, setAmount] = useState('1000');
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const [simulator, setSimulator] = useState<Checkout | null>(null);
    const [notice, setNotice] = useState<{ tone: 'green' | 'amber' | 'rose'; text: string } | null>(null);

    const confirm = async (rechargeId: number, payload: Record<string, string>) => {
        try {
            const { data } = await api.post(`/web/recharges/${rechargeId}/confirm`, payload);
            setNotice(data.data.status === 'paid'
                ? { tone: 'green', text: `${data.data.amount.formatted} added to your wallet.` }
                : { tone: 'amber', text: 'Payment received. Your wallet will update as soon as Razorpay confirms it.' });
        } catch (e) {
            setNotice({ tone: 'rose', text: apiError(e).message });
        } finally {
            router.reload({ only: ['wallet', 'transactions', 'recharges'] });
        }
    };

    const start = async () => {
        const paise = rupeesToPaise(amount);
        if (paise === null || paise < recharge.min.paise || paise > recharge.max.paise) {
            setError(`Enter an amount between ${recharge.min.formatted} and ${recharge.max.formatted}.`);
            return;
        }
        setBusy(true);
        setError(null);
        try {
            const { data } = await api.post('/web/recharges', { amount_paise: paise });
            const c: Checkout = data.data;
            if (c.provider === 'roxmint') { await openRoxmint(c); return; }
            setOpen(false);
            if (c.mode === 'fake') { setSimulator(c); return; }
            await loadRazorpay();
            const rzp = new window.Razorpay({
                key: c.key_id, order_id: c.order_id, amount: c.amount.paise, currency: c.currency, name: c.name, description: c.description,
                prefill: c.prefill, theme: { color: '#00E7F0' },
                handler: (resp: Record<string, string>) => confirm(c.recharge_id, resp),
                modal: { ondismiss: () => setNotice({ tone: 'amber', text: 'Payment was not completed. No money was taken.' }) },
            });
            rzp.on('payment.failed', () => setNotice({ tone: 'rose', text: 'The payment failed. No money was added. Try again or use another method.' }));
            rzp.open();
        } catch (e) {
            setError(apiError(e).message);
        } finally {
            setBusy(false);
        }
    };

    /** Roxmint hosted UPI checkout: go to Roxmint's page; it sends the customer back to /wallet/recharge/return. */
    const openRoxmint = async (c: Checkout) => {
        let url = c.checkout_url ?? null;
        // If Roxmint's answer was uncertain, the server retries with the same idempotency key; wait briefly for the link.
        for (let i = 0; !url && i < 6; i++) {
            await new Promise((r) => setTimeout(r, 2500));
            const { data } = await api.get(`/web/recharges/${c.recharge_id}/status`);
            if (data.data.state !== 'pending') break;
            url = data.data.checkout_url;
        }
        if (url) { window.location.assign(url); return; }
        setOpen(false);
        setNotice({ tone: 'amber', text: 'The UPI payment page is taking longer than usual to open. No money was taken. Check this recharge in a minute or try again.' });
        router.reload({ only: ['recharges'] });
    };

    const simulate = async (outcome: 'captured' | 'failed') => {
        if (!simulator) return;
        setBusy(true);
        try {
            const { data } = await api.post(`/web/recharges/${simulator.recharge_id}/simulate`, { outcome: outcome === 'failed' ? 'failed' : 'captured' });
            if (data.status !== 'captured') { setNotice({ tone: 'rose', text: 'The simulated payment failed. No money was added.' }); return; }
            await confirm(simulator.recharge_id, data);
        } finally {
            setBusy(false);
            setSimulator(null);
        }
    };

    return (
        <PortalLayout title="Wallet">
            {notice && <div className="mb-4"><Alert tone={notice.tone}>{notice.text}</Alert></div>}
            <div className="grid grid-cols-1 gap-6 lg:grid-cols-[minmax(0,1.1fr)_minmax(0,1fr)]">
                <section className="ee-angle relative overflow-hidden border border-ee-cyan/30 bg-gradient-to-br from-ee-raised to-ee-surface p-6">
                    <div className="ee-grid-bg absolute inset-0 opacity-60" aria-hidden />
                    <div className="relative">
                        <p className="text-xs uppercase tracking-[0.2em] text-ee-muted">Available credit</p>
                        <p className="mt-2 font-display text-5xl font-semibold tracking-tight">{wallet.available.formatted}</p>
                        <dl className="mt-4 grid max-w-sm grid-cols-2 gap-4 text-sm">
                            <div><dt className="text-ee-muted">Reserved for pending checks</dt><dd className={cx('font-display font-semibold', wallet.reserved.paise > 0 && 'text-ee-amber')}>{wallet.reserved.formatted}</dd></div>
                            <div><dt className="text-ee-muted">Posted balance</dt><dd className="font-display font-semibold">{wallet.posted.formatted}</dd></div>
                        </dl>
                        <div className="mt-6">
                            {can_recharge ? (
                                <Button size="lg" onClick={() => setOpen(true)}><Plus className="size-4" />Recharge Wallet</Button>
                            ) : (
                                <p className="text-sm text-ee-amber">{status === 'suspended' ? 'Recharges are blocked while your account is suspended.' : 'Recharge becomes available once your account is approved.'}</p>
                            )}
                        </div>
                    </div>
                </section>
                <Card title="Recharges">
                    {recharges.length === 0 ? <p className="text-sm text-ee-muted">No recharges yet.</p> : (
                        <ul className="divide-y divide-ee-border text-sm">
                            {recharges.map((r) => (
                                <li key={r.id} className="flex flex-wrap items-center gap-3 py-2.5">
                                    <span className="min-w-0 flex-1"><span className="block font-medium">{r.amount.formatted}</span><span className="text-xs text-ee-muted"><Mono>{r.receipt}</Mono> · {formatDate(r.created_at)}</span></span>
                                    <Badge tone={statusTone(r.status)}>{{ created: 'Awaiting payment', paid: 'Credited', failed: 'Failed', expired: 'Expired' }[r.status] ?? r.status}</Badge>
                                    {r.status === 'created' && r.provider === 'roxmint' && <Link href={`/wallet/recharge/return?recharge=${r.id}`} className="text-xs text-ee-cyan hover:underline">Check status</Link>}
                                    {r.status === 'paid' && <Link href={`/wallet/receipts/${r.id}`} className="inline-flex items-center gap-1 text-xs text-ee-cyan hover:underline"><FileText className="size-3.5" />Receipt</Link>}
                                </li>
                            ))}
                        </ul>
                    )}
                </Card>
            </div>

            <Card className="mt-6" title="Wallet activity" actions={<a href="/portal-api/v1/wallet/transactions/export" className="inline-flex items-center gap-1 text-xs text-ee-cyan hover:underline"><Download className="size-3.5" />Export CSV</a>}>
                {transactions.data.length === 0 ? <EmptyState icon={Clock} title="No transactions yet">Credits, check charges and reversals will appear here.</EmptyState> : (
                    <ul className="divide-y divide-ee-border">
                        {transactions.data.map((t) => (
                            <li key={t.id} className="flex flex-wrap items-center gap-3 py-3">
                                <span className={cx('flex size-9 items-center justify-center rounded-full border', t.direction === 'credit' ? 'border-ee-green/40 text-ee-green' : 'border-ee-border-strong text-ee-muted')}>
                                    {t.direction === 'credit' ? <ArrowDownLeft className="size-4" aria-label="Credit" /> : <ArrowUpRight className="size-4" aria-label="Debit" />}
                                </span>
                                <span className="min-w-0 flex-1">
                                    <span className="block text-sm font-medium">{t.label}</span>
                                    <span className="text-xs text-ee-muted">{t.type_label} · <Mono>{t.reference}</Mono> · {formatDate(t.created_at)}</span>
                                    {t.reason && <span className="block text-xs text-ee-faint">{t.reason}</span>}
                                </span>
                                <span className="text-right">
                                    <span className={cx('block font-display font-semibold', t.direction === 'credit' && 'text-ee-green')}>{t.direction === 'credit' ? '+' : ''}{t.amount.formatted}</span>
                                    <span className="text-xs text-ee-faint">Balance {t.balance_after.formatted}</span>
                                </span>
                            </li>
                        ))}
                    </ul>
                )}
                <Pagination links={transactions.links} />
            </Card>

            <Modal open={open} onClose={() => setOpen(false)} title="Recharge wallet"
                footer={<><Button variant="ghost" onClick={() => setOpen(false)}>Cancel</Button><Button onClick={start} loading={busy}>Continue to payment</Button></>}>
                <div className="space-y-4">
                    <div className="flex flex-wrap gap-2">
                        {recharge.presets.map((p) => (
                            <button key={p.paise} onClick={() => setAmount(String(p.paise / 100))} className={cx('rounded-ee border px-3 py-2 text-sm', rupeesToPaise(amount) === p.paise ? 'border-ee-cyan bg-ee-cyan/10 text-ee-cyan' : 'border-ee-border-strong text-ee-muted hover:text-ee-text')}>{p.formatted}</button>
                        ))}
                    </div>
                    <Field label="Amount (₹)" htmlFor="amount" error={error ?? undefined} hint={`Minimum ${recharge.min.formatted}, maximum ${recharge.max.formatted}. ${recharge.provider === 'roxmint' ? 'You pay by UPI on a secure Roxmint page.' : 'Paid securely with Razorpay.'}`}>
                        <Input id="amount" inputMode="decimal" value={amount} onChange={(e) => setAmount(e.target.value)} invalid={!!error} />
                    </Field>
                </div>
            </Modal>

            <Modal open={!!simulator} onClose={() => setSimulator(null)} title="Test payment (local simulator)"
                footer={<><Button variant="danger" onClick={() => simulate('failed')} loading={busy}>Fail payment</Button><Button onClick={() => simulate('captured')} loading={busy}>Pay {simulator?.amount.formatted}</Button></>}>
                <p className="text-sm text-ee-muted">Razorpay is in local simulator mode (<Mono>RAZORPAY_MODE=fake</Mono>). This dialog stands in for Razorpay Checkout; confirmation still goes through signature and payment verification on the server.</p>
                <p className="mt-3 text-sm">Order <Mono className="text-ee-cyan">{simulator?.order_id}</Mono></p>
            </Modal>
        </PortalLayout>
    );
}
