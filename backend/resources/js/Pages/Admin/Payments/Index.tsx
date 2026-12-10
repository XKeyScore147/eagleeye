import { Link, router, useForm } from '@inertiajs/react';
import { Download, RefreshCw } from 'lucide-react';
import { useState } from 'react';
import AdminLayout from '@/Layouts/AdminLayout';
import { Alert, Badge, Button, Card, Checkbox, Field, Input, Modal, Mono, Pagination, Select, Stat, Table, Tabs, Td, Textarea, cx, statusTone } from '@/Components/ui';
import { formatDate, formatPaise } from '@/lib/format';
import { LedgerRow, Paginated } from '@/types';

type Tab = 'orders' | 'events' | 'reviews' | 'ledger';
type Order = { id: number; receipt: string; user: { id: number; name: string; email: string }; amount: string; amount_paise: number; status: string; order_id: string | null; payment_id: string | null; utr?: string | null; provider?: string; refundable?: boolean; failure_reason: string | null; created_at: string; paid_at: string | null; refunded_paise: number; refunds: { kind: string; external_id: string; amount: string; status: string; shortfall: string | null }[] };
type Event = { id: number; source: string; event_id: string | null; type: string; order_id: string | null; payment_id: string | null; status: string; result: string | null; summary: Record<string, unknown> | null; at: string };
type Review = { id: number; kind: string; user: { id: number; name: string }; amount: string; description: string; status: string; resolution_note: string | null; at: string };
type Props = { tab: Tab; filters: { status?: string; q?: string }; counts: { orders_pending: number; reviews_open: number; events_failed: number }; orders?: Paginated<Order>; events?: Paginated<Event>; reviews?: Paginated<Review>; ledger?: Paginated<LedgerRow> };

export default function Index({ tab, filters, counts, orders, events, reviews, ledger }: Props) {
    const [q, setQ] = useState(filters.q ?? '');
    const go = (p: Record<string, string | undefined>) => router.get('/admin/payments', Object.fromEntries(Object.entries({ tab, ...filters, ...p }).filter(([, v]) => v)), { preserveState: true, replace: true });
    const [refund, setRefund] = useState<Order | null>(null);
    const rf = useForm({ amount_rupees: '', reason: '', confirmed: false });
    const [resolve, setResolve] = useState<Review | null>(null);
    const rs = useForm({ resolution_note: '' });
    const [exp, setExp] = useState({ from: '', to: '' });

    return (
        <AdminLayout title="Payments & billing" actions={<Button variant="secondary" onClick={() => router.post('/admin/payments/reconcile', {}, { preserveScroll: true })}><RefreshCw className="size-4" />Reconcile now</Button>}>
            <div className="mb-6 grid gap-4 sm:grid-cols-3">
                <Stat label="Unpaid orders" value={counts.orders_pending} hint="Created, awaiting payment" />
                <Stat label="Open billing reviews" value={counts.reviews_open} tone={counts.reviews_open ? 'amber' : undefined} />
                <Stat label="Failed webhook events" value={counts.events_failed} tone={counts.events_failed ? 'rose' : undefined} />
            </div>
            <Tabs value={tab} onChange={(t) => router.get('/admin/payments', { tab: t }, { preserveState: false })} tabs={[{ value: 'orders', label: 'Recharges' }, { value: 'events', label: 'Webhook events' }, { value: 'reviews', label: <>Billing review{counts.reviews_open > 0 && <span className="ml-1.5 rounded-full bg-ee-amber px-1.5 text-[10px] text-ee-ink">{counts.reviews_open}</span>}</> }, { value: 'ledger', label: 'Ledger' }]} />
            <Card className="mt-4">
                {tab === 'orders' && orders && <>
                    <div className="mb-4 flex flex-wrap gap-3">
                        <form className="flex-1" onSubmit={(e) => { e.preventDefault(); go({ q }); }}><Input placeholder="Receipt, order/payment ID, Roxmint reference, or user email" value={q} onChange={(e) => setQ(e.target.value)} /></form>
                        <Select className="w-44" value={filters.status ?? ''} onChange={(e) => go({ status: e.target.value })} aria-label="Status"><option value="">All statuses</option>{['created', 'paid', 'failed', 'expired', 'refunded', 'partially_refunded', 'disputed'].map((s) => <option key={s} value={s}>{s.replace('_', ' ')}</option>)}</Select>
                    </div>
                    <Table head={['Receipt', 'User', 'Amount', 'Status', 'Gateway', 'Created', '']}>
                        {orders.data.map((o) => (
                            <tr key={o.id}>
                                <Td mono>{o.receipt}</Td>
                                <Td><Link href={`/admin/users/${o.user.id}`} className="hover:text-ee-cyan">{o.user.name}</Link><span className="block text-xs text-ee-faint">{o.user.email}</span></Td>
                                <Td className="font-display">{o.amount}{o.refunded_paise > 0 && <span className="block text-xs text-ee-amber">Refunded {formatPaise(o.refunded_paise)}</span>}</Td>
                                <Td><Badge tone={statusTone(o.status)}>{o.status.replace('_', ' ')}</Badge>{o.failure_reason && <span className="block text-xs text-ee-faint">{o.failure_reason}</span>}{o.refunds.filter((r) => r.shortfall).map((r) => <span key={r.external_id} className="block text-xs text-ee-amber">Shortfall {r.shortfall}</span>)}</Td>
                                <Td className="font-mono text-[11px]"><span className="block font-sans text-xs text-ee-muted">{o.provider === 'roxmint' ? 'Roxmint UPI' : 'Razorpay'}</span>{o.order_id}<span className="block text-ee-faint">{o.payment_id}</span>{o.utr && <span className="block text-ee-faint">UTR {o.utr}</span>}</Td>
                                <Td className="whitespace-nowrap text-xs">{formatDate(o.created_at)}</Td>
                                <Td>{['paid', 'partially_refunded'].includes(o.status) && o.refundable !== false && <Button size="sm" variant="ghost" onClick={() => { rf.reset(); rf.clearErrors(); setRefund(o); }}>Refund</Button>}</Td>
                            </tr>
                        ))}
                    </Table>
                    <Pagination links={orders.links} />
                </>}

                {tab === 'events' && events && <>
                    <div className="mb-4"><Select className="w-44" value={filters.status ?? ''} onChange={(e) => go({ status: e.target.value })} aria-label="Status"><option value="">All</option><option value="processed">Processed</option><option value="duplicate">Duplicate</option><option value="ignored">Ignored</option><option value="failed">Failed</option></Select></div>
                    <Table head={['When', 'Source', 'Event', 'Order / payment', 'Status', 'Result']}>
                        {events.data.map((e) => (
                            <tr key={e.id}>
                                <Td className="whitespace-nowrap text-xs">{formatDate(e.at)}</Td>
                                <Td>{e.source}</Td>
                                <Td><span className="font-mono text-xs">{e.type}</span><span className="block font-mono text-[11px] text-ee-faint">{e.event_id}</span></Td>
                                <Td className="font-mono text-[11px]">{e.order_id}<span className="block text-ee-faint">{e.payment_id}</span></Td>
                                <Td><Badge tone={e.status === 'processed' ? 'green' : e.status === 'failed' ? 'rose' : 'neutral'}>{e.status}</Badge></Td>
                                <Td className="text-xs">{e.result}</Td>
                            </tr>
                        ))}
                    </Table>
                    <Pagination links={events.links} />
                </>}

                {tab === 'reviews' && reviews && <>
                    <div className="mb-4"><Select className="w-44" value={filters.status ?? 'open'} onChange={(e) => go({ status: e.target.value })} aria-label="Status"><option value="open">Open</option><option value="resolved">Resolved</option><option value="all">All</option></Select></div>
                    <Table head={['When', 'Type', 'User', 'Amount', 'Details', 'Status', '']}>
                        {reviews.data.map((r) => (
                            <tr key={r.id}>
                                <Td className="whitespace-nowrap text-xs">{formatDate(r.at)}</Td>
                                <Td>{r.kind.replace(/_/g, ' ')}</Td>
                                <Td><Link href={`/admin/users/${r.user.id}`} className="hover:text-ee-cyan">{r.user.name}</Link></Td>
                                <Td className="font-display">{r.amount}</Td>
                                <Td className="max-w-md text-xs">{r.description}{r.resolution_note && <span className="mt-1 block text-ee-green">Resolved: {r.resolution_note}</span>}</Td>
                                <Td><Badge tone={r.status === 'open' ? 'amber' : 'green'}>{r.status}</Badge></Td>
                                <Td>{r.status === 'open' && <Button size="sm" variant="ghost" onClick={() => { rs.reset(); setResolve(r); }}>Resolve</Button>}</Td>
                            </tr>
                        ))}
                    </Table>
                    <Pagination links={reviews.links} />
                </>}

                {tab === 'ledger' && ledger && <>
                    <div className="mb-4 flex flex-wrap items-end gap-3">
                        <form className="min-w-64 flex-1" onSubmit={(e) => { e.preventDefault(); go({ q }); }}><Input placeholder="Posting reference, external reference or user ID" value={q} onChange={(e) => setQ(e.target.value)} /></form>
                        <Input type="date" className="w-40" value={exp.from} onChange={(e) => setExp({ ...exp, from: e.target.value })} aria-label="Export from" />
                        <Input type="date" className="w-40" value={exp.to} onChange={(e) => setExp({ ...exp, to: e.target.value })} aria-label="Export to" />
                        <a href={`/admin/payments/export?${new URLSearchParams(Object.entries(exp).filter(([, v]) => v)).toString()}`} className="inline-flex h-10 items-center gap-2 rounded-ee border border-ee-border-strong px-4 text-sm hover:border-ee-cyan hover:text-ee-cyan"><Download className="size-4" />Export CSV</a>
                    </div>
                    <Table head={['When', 'User', 'Entry', 'Amount', 'Balance', 'Posting reference']}>
                        {ledger.data.map((e) => (
                            <tr key={e.id}>
                                <Td className="whitespace-nowrap text-xs">{formatDate(e.created_at)}</Td>
                                <Td>{e.user && <Link href={`/admin/users/${e.user.id}`} className="hover:text-ee-cyan">{e.user.name}</Link>}</Td>
                                <Td>{e.label}<span className="block text-xs text-ee-muted">{e.type_label}{e.admin && ` · ${e.admin}`}</span></Td>
                                <Td className={cx('font-display whitespace-nowrap', e.direction === 'credit' && 'text-ee-green')}>{e.direction === 'credit' ? '+' : '−'}{e.amount.formatted}</Td>
                                <Td className="whitespace-nowrap">{e.balance_after.formatted}</Td>
                                <Td mono>{e.posting_reference}</Td>
                            </tr>
                        ))}
                    </Table>
                    <Pagination links={ledger.links} />
                </>}
            </Card>

            <Modal open={!!refund} onClose={() => setRefund(null)} title={`Refund ${refund?.receipt}`} footer={<><Button variant="ghost" onClick={() => setRefund(null)}>Cancel</Button><Button variant="danger" disabled={!rf.data.confirmed} loading={rf.processing} onClick={() => rf.post(`/admin/payments/orders/${refund!.id}/refund`, { preserveScroll: true, onSuccess: () => setRefund(null) })}>Issue refund</Button></>}>
                <div className="space-y-4 text-sm">
                    <p>Paid {refund?.amount}{refund && refund.refunded_paise > 0 && <>, already refunded {formatPaise(refund.refunded_paise)}</>}. The refund goes back to the original payment method through Razorpay. The wallet is debited once Razorpay confirms it. If the user has already spent the credit, the shortfall is flagged for billing review.</p>
                    {(rf.errors as Record<string, string>).error && <Alert tone="rose">{(rf.errors as Record<string, string>).error}</Alert>}
                    <Field label="Amount (₹)" htmlFor="ra" error={rf.errors.amount_rupees} required><Input id="ra" inputMode="decimal" value={rf.data.amount_rupees} onChange={(e) => rf.setData('amount_rupees', e.target.value)} /></Field>
                    <Field label="Reason" htmlFor="rr" error={rf.errors.reason} required><Textarea id="rr" rows={2} value={rf.data.reason} onChange={(e) => rf.setData('reason', e.target.value)} /></Field>
                    <Checkbox label="I confirm this refund." checked={rf.data.confirmed} onChange={(v) => rf.setData('confirmed', v)} />
                </div>
            </Modal>
            <Modal open={!!resolve} onClose={() => setResolve(null)} title="Resolve billing review" footer={<><Button variant="ghost" onClick={() => setResolve(null)}>Cancel</Button><Button loading={rs.processing} onClick={() => rs.post(`/admin/payments/reviews/${resolve!.id}/resolve`, { preserveScroll: true, onSuccess: () => setResolve(null) })}>Mark resolved</Button></>}>
                <div className="space-y-4 text-sm">
                    <p>{resolve?.description}</p>
                    <p className="text-ee-muted">Resolving records your note only. Post any correcting credit or debit from the user's wallet so the ledger stays the source of truth.</p>
                    <Field label="Resolution note" htmlFor="rn" error={rs.errors.resolution_note} required><Textarea id="rn" rows={3} value={rs.data.resolution_note} onChange={(e) => rs.setData('resolution_note', e.target.value)} /></Field>
                </div>
            </Modal>
        </AdminLayout>
    );
}
