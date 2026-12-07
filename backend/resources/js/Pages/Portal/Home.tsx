import { Link } from '@inertiajs/react';
import { ArrowRight, Clock, Plus, ScanSearch } from 'lucide-react';
import PortalLayout from '@/Layouts/PortalLayout';
import CheckIcon from '@/Components/CheckIcon';
import { Alert, Badge, Card, EmptyState, LinkButton, Mono, OutcomeBadge, statusTone } from '@/Components/ui';
import { CheckSummary, Run, WalletSummary } from '@/types';
import { formatDate } from '@/lib/format';

type Application = { status: string; status_label: string; next_action: { label: string } | null; reviewer_message: string | null };

export default function Home({ wallet, application, recent_checks, recent_runs }: { wallet: WalletSummary; application: Application | null; recent_checks: CheckSummary[]; recent_runs: Run[] }) {
    return (
        <PortalLayout title="Home">
            {application && (
                <div className="mb-6">
                    <Alert tone={statusTone(application.status) === 'rose' ? 'rose' : 'amber'} title={`Account status: ${application.status_label}`}>
                        {application.reviewer_message ?? application.next_action?.label}
                        {['incomplete', 'more_info_required'].includes(application.status)
                            ? <Link href="/onboarding" className="mt-2 inline-block font-medium text-ee-cyan hover:underline">{application.status === 'incomplete' ? 'Finish signing up →' : 'Update your application →'}</Link>
                            : <Link href="/onboarding" className="mt-2 inline-block font-medium text-ee-cyan hover:underline">View your application →</Link>}
                    </Alert>
                </div>
            )}
            <div className="grid grid-cols-1 gap-6 lg:grid-cols-[minmax(0,1.2fr)_minmax(0,1fr)]">
                <section className="ee-angle relative overflow-hidden border border-ee-cyan/30 bg-gradient-to-br from-ee-raised to-ee-surface p-6" aria-label="Wallet balance">
                    <div className="ee-grid-bg absolute inset-0 opacity-60" aria-hidden />
                    <div className="relative">
                        <p className="text-xs uppercase tracking-[0.2em] text-ee-muted">Available balance</p>
                        <p className="mt-2 font-display text-5xl font-semibold tracking-tight">{wallet.available.formatted}</p>
                        {wallet.reserved.paise > 0 && (
                            <p className="mt-2 flex items-center gap-1.5 text-sm text-ee-amber"><Clock className="size-4" aria-hidden />{wallet.reserved.formatted} reserved for {wallet.pending_checks} pending check{wallet.pending_checks === 1 ? '' : 's'}</p>
                        )}
                        <div className="mt-6 flex flex-wrap gap-3">
                            <LinkButton href="/checks"><ScanSearch className="size-4" />Run a check</LinkButton>
                            <LinkButton href="/wallet" variant="secondary"><Plus className="size-4" />Recharge wallet</LinkButton>
                        </div>
                    </div>
                </section>
                <Card title="Recently used checks" actions={<Link href="/checks" className="text-xs text-ee-cyan hover:underline">All checks</Link>}>
                    {recent_checks.length === 0 ? (
                        <p className="text-sm text-ee-muted">Checks you run will appear here for quick access.</p>
                    ) : (
                        <ul className="grid gap-2 sm:grid-cols-2">
                            {recent_checks.map((c) => (
                                <li key={c.slug}>
                                    <Link href={`/checks/${c.slug}`} className="flex items-center gap-3 rounded-ee border border-ee-border bg-ee-bg/60 p-3 hover:border-ee-cyan/50">
                                        <span className="text-ee-cyan"><CheckIcon name={c.icon} /></span>
                                        <span className="min-w-0 flex-1"><span className="block truncate text-sm font-medium">{c.name}</span><span className="text-xs text-ee-muted">{c.price.formatted}</span></span>
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    )}
                </Card>
            </div>
            <Card title="Recent activity" className="mt-6" actions={<Link href="/activity" className="text-xs text-ee-cyan hover:underline">View all</Link>}>
                {recent_runs.length === 0 ? (
                    <EmptyState icon={ScanSearch} title="No checks yet">Run your first check to see results here.</EmptyState>
                ) : (
                    <ul className="divide-y divide-ee-border">
                        {recent_runs.map((r) => (
                            <li key={r.reference}>
                                <Link href={`/runs/${r.reference}`} className="flex flex-wrap items-center gap-3 py-3 hover:bg-ee-raised/40">
                                    <span className="text-ee-cyan"><CheckIcon name={r.check.icon} /></span>
                                    <span className="min-w-0 flex-1">
                                        <span className="block text-sm font-medium">{r.check.name}</span>
                                        <span className="text-xs text-ee-muted"><Mono>{r.reference}</Mono> · {formatDate(r.created_at)}</span>
                                    </span>
                                    <OutcomeBadge outcome={r.outcome} />
                                    <span className="w-20 text-right text-sm">{r.charged.paise ? `-${r.charged.formatted}` : <span className="text-ee-muted">₹0.00</span>}</span>
                                    <ArrowRight className="size-4 text-ee-faint" aria-hidden />
                                </Link>
                            </li>
                        ))}
                    </ul>
                )}
            </Card>
        </PortalLayout>
    );
}
