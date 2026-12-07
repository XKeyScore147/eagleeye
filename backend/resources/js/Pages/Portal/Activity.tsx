import { Link } from '@inertiajs/react';
import { History } from 'lucide-react';
import { useEffect, useState } from 'react';
import PortalLayout from '@/Layouts/PortalLayout';
import CheckIcon from '@/Components/CheckIcon';
import { Button, Card, EmptyState, Input, Mono, OutcomeBadge, Select } from '@/Components/ui';
import { api, apiError } from '@/lib/api';
import { formatDate } from '@/lib/format';
import { Run } from '@/types';

export default function Activity({ checks, retention_days }: { checks: { slug: string; name: string }[]; retention_days: number }) {
    const [filters, setFilters] = useState({ check: '', outcome: '', from: '', to: '' });
    const [rows, setRows] = useState<Run[]>([]);
    const [page, setPage] = useState({ current: 1, last: 1 });
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState<string | null>(null);

    const load = async (p = 1) => {
        setLoading(true);
        try {
            const params = Object.fromEntries(Object.entries({ ...filters, page: p }).filter(([, v]) => v !== ''));
            const { data } = await api.get('/runs', { params });
            setRows(p === 1 ? data.data : [...rows, ...data.data]);
            setPage({ current: data.meta.current_page, last: data.meta.last_page });
            setError(null);
        } catch (e) {
            setError(apiError(e).message);
        } finally {
            setLoading(false);
        }
    };
    useEffect(() => { load(1); }, [filters]); // eslint-disable-line react-hooks/exhaustive-deps

    return (
        <PortalLayout title="Activity">
            <h1 className="mb-1 font-display text-2xl font-semibold">Activity</h1>
            <p className="mb-5 text-sm text-ee-muted">Results stay available for {retention_days} days. Charges and references are kept in your wallet history.</p>
            <div className="mb-4 grid gap-3 sm:grid-cols-4">
                <Select aria-label="Check" value={filters.check} onChange={(e) => setFilters({ ...filters, check: e.target.value })}>
                    <option value="">All checks</option>
                    {checks.map((c) => <option key={c.slug} value={c.slug}>{c.name}</option>)}
                </Select>
                <Select aria-label="Outcome" value={filters.outcome} onChange={(e) => setFilters({ ...filters, outcome: e.target.value })}>
                    <option value="">All outcomes</option><option value="verified">Verified</option><option value="no_match">No Match</option><option value="failed">Failed</option><option value="pending">In progress</option>
                </Select>
                <Input type="date" aria-label="From date" value={filters.from} onChange={(e) => setFilters({ ...filters, from: e.target.value })} />
                <Input type="date" aria-label="To date" value={filters.to} onChange={(e) => setFilters({ ...filters, to: e.target.value })} />
            </div>
            <Card>
                {error && <p className="text-sm text-ee-rose">{error}</p>}
                {!loading && rows.length === 0 && !error && <EmptyState icon={History} title="No matching checks">Change the filters or run a new check.</EmptyState>}
                <ul className="divide-y divide-ee-border">
                    {rows.map((r) => (
                        <li key={r.reference}>
                            <Link href={`/runs/${r.reference}`} className="flex flex-wrap items-center gap-3 py-3 hover:bg-ee-raised/40">
                                <span className="text-ee-cyan"><CheckIcon name={r.check.icon} /></span>
                                <span className="min-w-0 flex-1">
                                    <span className="block text-sm font-medium">{r.check.name} <span className="text-ee-muted">· {r.inputs.map((i) => i.value).join(', ')}</span></span>
                                    <span className="text-xs text-ee-muted"><Mono>{r.reference}</Mono> · {formatDate(r.created_at)}{r.result_expired && ' · result expired'}{r.result_viewed && ' · result viewed'}{r.result_available && <span className="text-ee-cyan"> · result ready, shown once</span>}</span>
                                </span>
                                <OutcomeBadge outcome={r.outcome} />
                                <span className="w-20 text-right text-sm">{r.charged.paise ? `-${r.charged.formatted}` : '₹0.00'}</span>
                            </Link>
                        </li>
                    ))}
                </ul>
                {page.current < page.last && <div className="pt-4 text-center"><Button variant="secondary" onClick={() => load(page.current + 1)} loading={loading}>Load more</Button></div>}
            </Card>
        </PortalLayout>
    );
}
