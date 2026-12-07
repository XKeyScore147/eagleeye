import { Link, router } from '@inertiajs/react';
import { AlertTriangle } from 'lucide-react';
import { useState } from 'react';
import AdminLayout from '@/Layouts/AdminLayout';
import { Alert, Button, Card, Field, Input, Table, Td, cx } from '@/Components/ui';
import { formatDate } from '@/lib/format';

type Money = { paise: number; formatted: string };
type Sums = { runs: number; found: number; not_found: number; failed: number; revenue: Money; cost: Money; profit: Money; margin: number | null; unknown_cost: number };
type Props = {
    filters: { from: string; to: string };
    total: Sums;
    by_check: (Sums & { id: number; name: string; cost_per_call: string | null })[];
    by_client: (Sums & { id: number; name: string | null; email: string | null })[];
    by_day: (Sums & { day: string })[];
    checks_without_cost: { id: number; name: string }[];
};

/** Profit is shown in text ink with a sign; the word "loss" carries polarity, not color alone. */
const Profit = ({ m }: { m: Money }) => <span className={cx('font-medium', m.paise < 0 && 'text-ee-rose')}>{m.paise < 0 ? `Loss ${m.formatted.replace('-', '')}` : m.formatted}</span>;
const margin = (s: Sums) => (s.margin === null ? '—' : `${s.margin}%`);

function Tile({ label, value, note }: { label: string; value: React.ReactNode; note?: string }) {
    return (
        <div className="rounded-ee border border-ee-border bg-ee-surface p-4">
            <p className="text-xs text-ee-muted">{label}</p>
            <p className="mt-1 font-display text-2xl font-semibold">{value}</p>
            {note && <p className="mt-1 text-xs text-ee-muted">{note}</p>}
        </div>
    );
}

export default function Index({ filters, total, by_check, by_client, by_day, checks_without_cost }: Props) {
    const [from, setFrom] = useState(filters.from);
    const [to, setTo] = useState(filters.to);
    const apply = (f: string, t: string) => router.get('/admin/profit', { from: f, to: t }, { preserveState: true });
    const preset = (days: number) => { const end = new Date(); const start = new Date(); start.setDate(end.getDate() - days + 1); const iso = (d: Date) => d.toISOString().slice(0, 10); setFrom(iso(start)); setTo(iso(end)); apply(iso(start), iso(end)); };

    return (
        <AdminLayout title="Profit & Loss">
            <div className="space-y-6">
                <div className="flex flex-wrap items-end gap-3">
                    <Field label="From" htmlFor="pf"><Input id="pf" type="date" value={from} onChange={(e) => setFrom(e.target.value)} /></Field>
                    <Field label="To" htmlFor="pt"><Input id="pt" type="date" value={to} onChange={(e) => setTo(e.target.value)} /></Field>
                    <Button onClick={() => apply(from, to)}>Apply</Button>
                    <span className="ml-auto flex gap-1">{[7, 30, 90, 365].map((d) => <Button key={d} size="sm" variant="ghost" onClick={() => preset(d)}>{d === 365 ? '1 year' : `${d} days`}</Button>)}</span>
                </div>

                {checks_without_cost.length > 0 && (
                    <Alert tone="amber" title="Some checks have no cost set">
                        Their runs count as ₹0 cost, so profit looks higher than it is. Set your cost per call in each check's Details:{' '}
                        {checks_without_cost.map((c, i) => <span key={c.id}>{i > 0 && ', '}<Link href={`/admin/api-builder/${c.id}`} className="underline">{c.name}</Link></span>)}.
                    </Alert>
                )}

                <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <Tile label="Revenue (charged to clients)" value={total.revenue.formatted} note={`${total.found + total.not_found} charged of ${total.runs} runs`} />
                    <Tile label="Your provider cost" value={total.cost.formatted} note={total.unknown_cost > 0 ? `${total.unknown_cost} runs without a cost` : undefined} />
                    <Tile label={total.profit.paise < 0 ? 'Loss' : 'Profit'} value={<Profit m={total.profit} />} />
                    <Tile label="Margin" value={margin(total)} note="Profit as a share of revenue" />
                </div>

                <Card title="By check">
                    {by_check.length === 0 ? <p className="text-sm text-ee-muted">No completed runs in this period.</p> : (
                        <Table head={['Check', 'Runs', 'Found / Not found / Failed', 'Your cost per call', 'Revenue', 'Cost', 'Profit', 'Margin']}>
                            {by_check.map((r) => (
                                <tr key={r.id}>
                                    <Td><Link href={`/admin/api-builder/${r.id}`} className="font-medium hover:text-ee-cyan">{r.name}</Link></Td>
                                    <Td>{r.runs}</Td>
                                    <Td className="text-ee-muted">{r.found} / {r.not_found} / {r.failed}</Td>
                                    <Td>{r.cost_per_call ?? <span className="inline-flex items-center gap-1 text-ee-amber"><AlertTriangle className="size-3.5" />Not set</span>}</Td>
                                    <Td>{r.revenue.formatted}</Td>
                                    <Td>{r.cost.formatted}</Td>
                                    <Td><Profit m={r.profit} /></Td>
                                    <Td>{margin(r)}</Td>
                                </tr>
                            ))}
                        </Table>
                    )}
                </Card>

                <Card title="By client">
                    {by_client.length === 0 ? <p className="text-sm text-ee-muted">No completed runs in this period.</p> : (
                        <Table head={['Client', 'Runs', 'Revenue', 'Cost', 'Profit', 'Margin']}>
                            {by_client.map((r) => (
                                <tr key={r.id}>
                                    <Td><Link href={`/admin/users/${r.id}`} className="hover:text-ee-cyan"><span className="block font-medium">{r.name}</span><span className="text-xs text-ee-muted">{r.email}</span></Link></Td>
                                    <Td>{r.runs}</Td>
                                    <Td>{r.revenue.formatted}</Td>
                                    <Td>{r.cost.formatted}</Td>
                                    <Td><Profit m={r.profit} /></Td>
                                    <Td>{margin(r)}</Td>
                                </tr>
                            ))}
                        </Table>
                    )}
                </Card>

                <Card title="By day">
                    {by_day.length === 0 ? <p className="text-sm text-ee-muted">No completed runs in this period.</p> : (
                        <Table head={['Day', 'Runs', 'Revenue', 'Cost', 'Profit']}>
                            {by_day.map((r) => (
                                <tr key={r.day}>
                                    <Td>{formatDate(r.day).replace(/,?\s*\d{1,2}:\d{2}.*$/, '')}</Td>
                                    <Td>{r.runs}</Td>
                                    <Td>{r.revenue.formatted}</Td>
                                    <Td>{r.cost.formatted}</Td>
                                    <Td><Profit m={r.profit} /></Td>
                                </tr>
                            ))}
                        </Table>
                    )}
                </Card>
                <p className="text-xs text-ee-muted">Revenue is what clients were charged for checks in the period. Wallet top-ups are prepaid balance and are not counted. Each run's cost is fixed when it finishes, from the check's cost and billing basis at that time.</p>
            </div>
        </AdminLayout>
    );
}
