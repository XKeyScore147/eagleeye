import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import AdminLayout from '@/Layouts/AdminLayout';
import { Button, Card, Input, OutcomeBadge, Pagination, Select, Table, Td, FilterPanel } from '@/Components/ui';
import { formatDate } from '@/lib/format';
import { Paginated } from '@/types';

type Row = { reference: string; user: { id: number; name: string | null }; check: string; status: string; outcome: string | null; failure_code: string | null; http_status: number | null; transport_error: string | null; host: string | null; duration_ms: number | null; price: string; charged: string; at: string };
type Filters = Partial<Record<'user' | 'check' | 'provider' | 'http_status' | 'outcome' | 'from' | 'to' | 'charged', string>>;

export default function Index({ filters, checks, runs }: { filters: Filters; checks: { slug: string; name: string }[]; runs: Paginated<Row> }) {
    const [f, setF] = useState<Filters>(filters);
    const apply = (next: Filters = f) => router.get('/admin/activity', Object.fromEntries(Object.entries(next).filter(([, v]) => v)), { preserveState: true, replace: true });
    const set = (k: keyof Filters, v: string) => setF((s) => ({ ...s, [k]: v }));
    return (
        <AdminLayout title="Activity">
            <Card>
                <FilterPanel active={Object.values(filters).filter(Boolean).length}>
                <form onSubmit={(e) => { e.preventDefault(); apply(); }} className="grid gap-3 md:grid-cols-4 xl:grid-cols-8">
                    <Input className="xl:col-span-2" placeholder="User name, email or ID" value={f.user ?? ''} onChange={(e) => set('user', e.target.value)} aria-label="User" />
                    <Select value={f.check ?? ''} onChange={(e) => set('check', e.target.value)} aria-label="Check"><option value="">All checks</option>{checks.map((c) => <option key={c.slug} value={c.slug}>{c.name}</option>)}</Select>
                    <Input placeholder="Provider host" value={f.provider ?? ''} onChange={(e) => set('provider', e.target.value)} aria-label="Provider" />
                    <Select value={f.outcome ?? ''} onChange={(e) => set('outcome', e.target.value)} aria-label="Outcome"><option value="">Any outcome</option><option value="verified">Found</option><option value="no_match">Not found</option><option value="failed">Failed</option><option value="pending">In progress</option></Select>
                    <Select value={f.http_status ?? ''} onChange={(e) => set('http_status', e.target.value)} aria-label="HTTP status"><option value="">Any HTTP</option><option value="200">200</option><option value="400">400</option><option value="401">401</option><option value="404">404</option><option value="429">429</option><option value="500">500</option><option value="502">502</option><option value="503">503</option><option value="none">No response</option></Select>
                    <Select value={f.charged ?? ''} onChange={(e) => set('charged', e.target.value)} aria-label="Charged"><option value="">Charged or not</option><option value="yes">Charged</option><option value="no">Not charged</option></Select>
                    <div className="flex gap-2 xl:col-span-1"><Button type="submit" className="flex-1">Filter</Button></div>
                    <Input type="date" value={f.from ?? ''} onChange={(e) => set('from', e.target.value)} aria-label="From" />
                    <Input type="date" value={f.to ?? ''} onChange={(e) => set('to', e.target.value)} aria-label="To" />
                    {Object.values(filters).some(Boolean) && <Button type="button" variant="ghost" onClick={() => { setF({}); apply({}); }}>Clear</Button>}
                </form>
                </FilterPanel>
                <Table head={['Reference', 'User', 'Check', 'Outcome', 'Provider', 'Charged', 'When']}>
                    {runs.data.map((r) => (
                        <tr key={r.reference} className="hover:bg-ee-raised/40">
                            <Td><Link href={`/admin/activity/${r.reference}`} className="font-mono text-xs text-ee-cyan hover:underline">{r.reference}</Link></Td>
                            <Td><Link href={`/admin/users/${r.user.id}`} className="hover:text-ee-cyan">{r.user.name}</Link><span className="block text-xs text-ee-faint">#{r.user.id}</span></Td>
                            <Td>{r.check}</Td>
                            <Td><OutcomeBadge outcome={r.status === 'pending' || r.status === 'processing' ? null : r.outcome} />{r.failure_code && <span className="block font-mono text-[11px] text-ee-faint">{r.failure_code}</span>}</Td>
                            <Td className="text-xs">{r.http_status ?? r.transport_error ?? '—'}{r.duration_ms != null && <span className="text-ee-faint"> · {r.duration_ms} ms</span>}<span className="block text-ee-faint">{r.host}</span></Td>
                            <Td>{r.charged}<span className="block text-xs text-ee-faint">of {r.price}</span></Td>
                            <Td className="whitespace-nowrap text-xs">{formatDate(r.at)}</Td>
                        </tr>
                    ))}
                </Table>
                <Pagination links={runs.links} />
            </Card>
        </AdminLayout>
    );
}
