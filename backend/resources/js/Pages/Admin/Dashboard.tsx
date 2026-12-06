import { Link } from '@inertiajs/react';
import { AlertTriangle, BadgeCheck, CreditCard } from 'lucide-react';
import AdminLayout from '@/Layouts/AdminLayout';
import { Badge, Card, EmptyState, Mono, Stat } from '@/Components/ui';
import { formatDate, humanize } from '@/lib/format';

type Props = {
    stats: Record<string, any>;
    daily: { date: string; verified: number; no_match: number; failed: number }[];
    pending: { id: number; name: string; email: string; submitted_at: string; resubmission: boolean }[];
    failed_checks: { reference: string; check: string; user: string; code: string; http_status: number | null; at: string }[];
    payment_exceptions: { id: number; kind: string; user: string; amount: string; description: string; at: string }[];
};

function VolumeChart({ daily }: { daily: Props['daily'] }) {
    const max = Math.max(1, ...daily.map((d) => d.verified + d.no_match + d.failed));
    return (
        <div>
            <div className="flex h-36 items-end gap-2" role="img" aria-label="Checks per day for the last 7 days, stacked by outcome">
                {daily.map((d) => {
                    const total = d.verified + d.no_match + d.failed;
                    return (
                        <div key={d.date} className="flex flex-1 flex-col items-center gap-1">
                            <div className="flex w-full max-w-10 flex-col-reverse overflow-hidden rounded-t" style={{ height: `${(total / max) * 120}px` }} title={`${d.date}: ${d.verified} verified, ${d.no_match} no match, ${d.failed} failed`}>
                                <div className="bg-ee-cyan" style={{ flex: d.verified }} />
                                <div className="bg-ee-muted/60" style={{ flex: d.no_match }} />
                                <div className="bg-ee-rose" style={{ flex: d.failed }} />
                            </div>
                            <span className="text-[10px] text-ee-faint">{d.date}</span>
                        </div>
                    );
                })}
            </div>
            <div className="mt-3 flex gap-4 text-xs text-ee-muted">
                <span className="flex items-center gap-1.5"><span className="size-2.5 rounded-sm bg-ee-cyan" />Verified</span>
                <span className="flex items-center gap-1.5"><span className="size-2.5 rounded-sm bg-ee-muted/60" />No Match</span>
                <span className="flex items-center gap-1.5"><span className="size-2.5 rounded-sm bg-ee-rose" />Failed</span>
            </div>
        </div>
    );
}

export default function Dashboard({ stats, daily, pending, failed_checks, payment_exceptions }: Props) {
    return (
        <AdminLayout title="Dashboard">
            <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <Stat label="Pending approvals" value={stats.pending_approvals} hint={`${stats.more_info} awaiting user updates`} tone={stats.pending_approvals > 0 ? 'amber' : undefined} />
                <Stat label="Failed checks (7d)" value={stats.failed_7d} hint={stats.success_rate !== null ? `${stats.success_rate}% completed of ${stats.checks_7d}` : 'No checks yet'} tone={stats.failed_7d > 0 ? 'rose' : undefined} />
                <Stat label="Payment exceptions" value={stats.open_billing_reviews + stats.failed_payment_events} hint={`${stats.pending_recharges} recharges pending >15 min`} tone={stats.open_billing_reviews + stats.failed_payment_events > 0 ? 'rose' : undefined} />
                <Stat label="Wallet funding (7d)" value={stats.funding_7d} hint={`Check revenue ${stats.revenue_7d}`} />
            </div>
            <div className="mt-6 grid gap-6 xl:grid-cols-3">
                <Card title="Pending approvals" actions={<Link href="/admin/approvals" className="text-xs text-ee-cyan hover:underline">Open queue</Link>}>
                    {pending.length === 0 ? <EmptyState icon={BadgeCheck} title="Queue is clear" /> : (
                        <ul className="divide-y divide-ee-border text-sm">
                            {pending.map((p) => (
                                <li key={p.id}><Link href={`/admin/approvals/${p.id}`} className="flex items-center gap-2 py-2.5 hover:text-ee-cyan">
                                    <span className="flex-1"><span className="block">{p.name}</span><span className="text-xs text-ee-muted">{p.email} · {formatDate(p.submitted_at)}</span></span>
                                    {p.resubmission && <Badge tone="amber">Resubmitted</Badge>}
                                </Link></li>
                            ))}
                        </ul>
                    )}
                </Card>
                <Card title="Recent failed checks" actions={<Link href="/admin/activity?outcome=failed" className="text-xs text-ee-cyan hover:underline">View all</Link>}>
                    {failed_checks.length === 0 ? <EmptyState icon={AlertTriangle} title="No failures" /> : (
                        <ul className="divide-y divide-ee-border text-sm">
                            {failed_checks.map((f) => (
                                <li key={f.reference}><Link href={`/admin/activity/${f.reference}`} className="flex items-center gap-2 py-2.5 hover:text-ee-cyan">
                                    <span className="flex-1"><span className="block">{f.check} <span className="text-ee-muted">· {f.user}</span></span><span className="text-xs text-ee-muted"><Mono>{f.reference}</Mono> · {formatDate(f.at)}</span></span>
                                    <Badge tone="rose">{f.http_status ? `HTTP ${f.http_status}` : humanize(f.code)}</Badge>
                                </Link></li>
                            ))}
                        </ul>
                    )}
                </Card>
                <Card title="Payment exceptions" actions={<Link href="/admin/payments?tab=reviews" className="text-xs text-ee-cyan hover:underline">Billing review</Link>}>
                    {payment_exceptions.length === 0 ? <EmptyState icon={CreditCard} title="No open exceptions" /> : (
                        <ul className="divide-y divide-ee-border text-sm">
                            {payment_exceptions.map((p) => (
                                <li key={p.id} className="py-2.5"><span className="flex items-center gap-2"><Badge tone="rose">{humanize(p.kind)}</Badge><span className="font-medium">{p.amount}</span></span><span className="mt-1 block text-xs text-ee-muted">{p.user} · {p.description}</span></li>
                            ))}
                        </ul>
                    )}
                </Card>
            </div>
            <div className="mt-6 grid gap-6 lg:grid-cols-[2fr_1fr]">
                <Card title="Check volume, last 7 days"><VolumeChart daily={daily} /></Card>
                <Card title="Accounts (7 days)">
                    <dl className="space-y-3 text-sm">
                        <div className="flex justify-between"><dt className="text-ee-muted">New applications</dt><dd className="font-display font-semibold">{stats.new_applications_7d}</dd></div>
                        <div className="flex justify-between"><dt className="text-ee-muted">Approved</dt><dd className="font-display font-semibold">{stats.approved_7d}</dd></div>
                        <div className="flex justify-between"><dt className="text-ee-muted">Checks run</dt><dd className="font-display font-semibold">{stats.checks_7d}</dd></div>
                    </dl>
                </Card>
            </div>
        </AdminLayout>
    );
}
