import { Link, router } from '@inertiajs/react';
import { ArrowDownRight, ArrowUpRight, CheckCircle2, ChevronRight, Minus } from 'lucide-react';
import AdminLayout from '@/Layouts/AdminLayout';
import { Card, EmptyState, Table, Td, cx } from '@/Components/ui';
import { StackedBars, TrendChart, type Series } from '@/Components/Charts';
import { formatDate, humanize } from '@/lib/format';

type Kpi = { value: number; money: string | null; previous: number; change: number | null };
type Props = {
    range: string;
    ranges: Record<string, string>;
    show_money: boolean;
    kpis: {
        revenue: Kpi; funding: Kpi; active_customers: Kpi;
        profit: Kpi & { margin: number | null; unknown_cost: number };
        checks: Kpi & { success_rate: number | null; failed: number };
        signups: Kpi & { approved: number };
        balances: { value: number; money: string; customers: number };
    };
    series: { label: string; revenue: number; funding: number; found: number; not_found: number; failed: number }[];
    attention: { count: number; tone: 'amber' | 'rose' | 'neutral'; label: string; href: string; hint: string | null }[];
    top_checks: { id: number; name: string; runs: number; failure_rate: number; revenue: string }[];
    top_customers: { id: number; name: string; runs: number; spent: string; balance: string }[];
    providers: { host: string; calls: number; error_rate: number; avg_ms: number | null; last_at: string | null }[];
    activity: { id: number; action: string; at: string | null; actor: string; user: { id: number; name: string | null } | null }[];
};

const money: Series[] = [
    { key: 'revenue', label: 'Check revenue', color: 'var(--color-ee-cyan)' },
    { key: 'funding', label: 'Wallet top-ups', color: '#a78bfa' },
];
const outcomes: Series[] = [
    { key: 'found', label: 'Found', color: 'var(--color-ee-cyan)' },
    { key: 'not_found', label: 'Not found', color: '#4b6584' },
    { key: 'failed', label: 'Failed', color: 'var(--color-ee-rose)' },
];

function Change({ kpi, invert }: { kpi: Kpi; invert?: boolean }) {
    if (kpi.change === null) return <span className="text-ee-faint">{kpi.previous === 0 && kpi.value > 0 ? 'New this period' : 'No earlier data'}</span>;
    const up = kpi.change > 0;
    const good = kpi.change === 0 ? null : up !== !!invert;
    const Icon = kpi.change === 0 ? Minus : up ? ArrowUpRight : ArrowDownRight;
    return (
        <span className={cx('inline-flex items-center gap-0.5 font-medium', good === true && 'text-ee-green', good === false && 'text-ee-rose', good === null && 'text-ee-muted')}>
            <Icon className="size-3.5" aria-hidden />{Math.abs(kpi.change)}%<span className="ml-1 font-normal text-ee-faint">vs previous</span>
        </span>
    );
}

function Tile({ label, value, kpi, extra, href }: { label: string; value: string; kpi?: Kpi; extra?: React.ReactNode; href?: string }) {
    const body = (
        <>
            <p className="text-[11px] uppercase tracking-wider text-ee-faint">{label}</p>
            <p className="mt-1 truncate font-display text-xl font-semibold text-ee-text sm:text-2xl">{value}</p>
            <div className="mt-1 space-y-0.5 text-xs">
                {kpi && <p><Change kpi={kpi} /></p>}
                {extra && <p className="text-ee-muted">{extra}</p>}
            </div>
        </>
    );
    const cls = 'block min-w-0 rounded-ee border border-ee-border bg-ee-surface p-3.5 sm:p-4';
    return href ? <Link href={href} prefetch className={cx(cls, 'transition-colors hover:border-ee-border-strong')}>{body}</Link> : <div className={cls}>{body}</div>;
}

const toneDot = { amber: 'bg-ee-amber', rose: 'bg-ee-rose', neutral: 'bg-ee-faint' };

export default function Dashboard(p: Props) {
    const k = p.kpis;
    const period = p.range === 'today' ? 'today' : `last ${p.ranges[p.range].toLowerCase()}`;
    const totalChecks = p.series.reduce((a, s) => a + s.found + s.not_found + s.failed, 0);

    return (
        <AdminLayout title="Dashboard">
            <div className="mb-5 flex flex-wrap items-end justify-between gap-3">
                <div>
                    <h1 className="font-display text-xl font-semibold text-ee-text">Overview</h1>
                    <p className="text-sm text-ee-muted">Numbers for {period}, compared with the period before.</p>
                </div>
                <div role="group" aria-label="Time range" className="flex rounded-ee border border-ee-border bg-ee-surface p-0.5">
                    {Object.entries(p.ranges).map(([key, label]) => (
                        <button key={key} type="button" aria-pressed={p.range === key}
                            onClick={() => router.get('/admin', key === '30d' ? {} : { range: key }, { preserveScroll: true, preserveState: true, replace: true })}
                            className={cx('rounded-[6px] px-3 py-1.5 text-xs font-medium whitespace-nowrap transition-colors', p.range === key ? 'bg-ee-raised text-ee-text' : 'text-ee-muted hover:text-ee-text')}>
                            {label}
                        </button>
                    ))}
                </div>
            </div>

            <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                {p.show_money && <Tile label="Revenue" value={k.revenue.money ?? ''} kpi={k.revenue} href="/admin/profit" />}
                {p.show_money && <Tile label="Profit" value={k.profit.money ?? ''} kpi={k.profit} href="/admin/profit"
                    extra={k.profit.margin !== null ? <>{k.profit.margin}% margin{k.profit.unknown_cost > 0 && <span className="text-ee-amber"> · some costs unset</span>}</> : null} />}
                {p.show_money && <Tile label="Wallet top-ups" value={k.funding.money ?? ''} kpi={k.funding} href="/admin/payments" />}
                {p.show_money && <Tile label="Customer balances" value={k.balances.money} extra={`Held by ${k.balances.customers} customer${k.balances.customers === 1 ? '' : 's'}`} />}
                <Tile label="Checks run" value={k.checks.value.toLocaleString('en-IN')} kpi={k.checks} href="/admin/activity"
                    extra={k.checks.success_rate !== null ? `${k.checks.success_rate}% completed · ${k.checks.failed} failed` : null} />
                <Tile label="Active customers" value={String(k.active_customers.value)} kpi={k.active_customers} extra="Ran at least one check" />
                <Tile label="Sign-ups" value={String(k.signups.value)} kpi={k.signups} href="/admin/approvals" extra={`${k.signups.approved} approved in this period`} />
            </div>

            <div className="mt-5 grid gap-5 lg:grid-cols-3">
                <Card title="Needs attention" className="self-start lg:col-span-1 lg:row-span-2">
                    {p.attention.length === 0 ? (
                        <EmptyState icon={CheckCircle2} title="All clear">Nothing is waiting for you.</EmptyState>
                    ) : (
                        <ul className="-mx-5 -my-5 divide-y divide-ee-border">
                            {p.attention.map((a) => (
                                <li key={a.label}>
                                    <Link href={a.href} prefetch className="flex items-start gap-3 px-5 py-3 transition-colors hover:bg-ee-raised">
                                        <span className={cx('mt-1.5 size-2 shrink-0 rounded-full', toneDot[a.tone])} aria-hidden />
                                        <span className="min-w-0 flex-1">
                                            <span className="block text-sm text-ee-text">{a.label}</span>
                                            {a.hint && <span className="block text-xs text-ee-muted">{a.hint}</span>}
                                        </span>
                                        <span className="font-mono text-sm font-semibold text-ee-text">{a.count}</span>
                                        <ChevronRight className="mt-0.5 size-4 shrink-0 text-ee-faint" aria-hidden />
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    )}
                </Card>

                {p.show_money && (
                    <Card title="Money in" className="lg:col-span-2">
                        <TrendChart data={p.series} series={money} label="Check revenue and wallet top-ups over time" />
                    </Card>
                )}
                <Card title={<>Checks by outcome <span className="ml-1 font-sans text-xs font-normal text-ee-faint">{totalChecks.toLocaleString('en-IN')} total</span></>} className={cx(p.show_money ? 'lg:col-span-2' : 'lg:col-span-2 lg:row-span-2')}>
                    <StackedBars data={p.series} series={outcomes} label="Checks per period stacked by outcome" />
                </Card>
            </div>

            <div className="mt-5 grid items-start gap-5 lg:grid-cols-2">
                <Card title="Most used checks" actions={<Link href="/admin/checks" className="text-xs text-ee-cyan">All checks</Link>}>
                    <div className="-my-5 sm:-mx-5">
                        <Table head={['Check', 'Runs', 'Failed', ...(p.show_money ? ['Revenue'] : [])]} empty={p.top_checks.length === 0 ? <p className="p-5 text-sm text-ee-muted">No checks run in this period.</p> : undefined}>
                            {p.top_checks.map((c) => (
                                <tr key={c.id}>
                                    <Td>{c.name}</Td>
                                    <Td mono>{c.runs}</Td>
                                    <Td mono className={c.failure_rate >= 10 ? 'text-ee-rose' : ''}>{c.failure_rate}%</Td>
                                    {p.show_money && <Td mono>{c.revenue}</Td>}
                                </tr>
                            ))}
                        </Table>
                    </div>
                </Card>

                {p.show_money && (
                    <Card title="Top customers" actions={<Link href="/admin/users" className="text-xs text-ee-cyan">All customers</Link>}>
                        <div className="-my-5 sm:-mx-5">
                            <Table head={['Customer', 'Checks', 'Spent', 'Balance']} empty={p.top_customers.length === 0 ? <p className="p-5 text-sm text-ee-muted">No customer activity in this period.</p> : undefined}>
                                {p.top_customers.map((c) => (
                                    <tr key={c.id}>
                                        <Td><Link href={`/admin/users/${c.id}`} className="text-ee-text hover:text-ee-cyan">{c.name}</Link></Td>
                                        <Td mono>{c.runs}</Td>
                                        <Td mono>{c.spent}</Td>
                                        <Td mono>{c.balance}</Td>
                                    </tr>
                                ))}
                            </Table>
                        </div>
                    </Card>
                )}

                <Card title="Data providers">
                    <div className="-my-5 sm:-mx-5">
                        <Table head={['Provider', 'Calls', 'Errors', 'Avg time', 'Last call']} empty={p.providers.length === 0 ? <p className="p-5 text-sm text-ee-muted">No provider calls in this period.</p> : undefined}>
                            {p.providers.map((v) => (
                                <tr key={v.host}>
                                    <Td mono>{v.host}</Td>
                                    <Td mono>{v.calls}</Td>
                                    <Td mono className={v.error_rate >= 10 ? 'text-ee-rose' : v.error_rate >= 3 ? 'text-ee-amber' : ''}>{v.error_rate}%</Td>
                                    <Td mono>{v.avg_ms !== null ? `${v.avg_ms} ms` : '—'}</Td>
                                    <Td>{formatDate(v.last_at)}</Td>
                                </tr>
                            ))}
                        </Table>
                    </div>
                </Card>

                <Card title="Recent activity" actions={<Link href="/admin/audit" className="text-xs text-ee-cyan">Audit log</Link>}>
                    {p.activity.length === 0 ? <p className="text-sm text-ee-muted">Nothing yet.</p> : (
                        <ol className="-my-2 divide-y divide-ee-border">
                            {p.activity.map((e) => (
                                <li key={e.id} className="flex items-baseline justify-between gap-3 py-2 text-sm">
                                    <span className="min-w-0">
                                        <span className="text-ee-text">{humanize(e.action.replace(/\./g, ' '))}</span>
                                        <span className="block truncate text-xs text-ee-muted">
                                            by {e.actor}
                                            {e.user && e.user.name && e.actor !== e.user.name && <> · <Link href={`/admin/users/${e.user.id}`} className="hover:text-ee-cyan">{e.user.name}</Link></>}
                                        </span>
                                    </span>
                                    <span className="shrink-0 text-xs text-ee-faint">{formatDate(e.at)}</span>
                                </li>
                            ))}
                        </ol>
                    )}
                </Card>
            </div>
        </AdminLayout>
    );
}
