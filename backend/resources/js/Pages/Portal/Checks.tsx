import { Link } from '@inertiajs/react';
import { Lock, Search } from 'lucide-react';
import { useMemo, useState } from 'react';
import PortalLayout from '@/Layouts/PortalLayout';
import CheckIcon from '@/Components/CheckIcon';
import { Alert, EmptyState, Input } from '@/Components/ui';
import { CheckSummary } from '@/types';

export default function Checks({ checks, approved, status_label }: { checks: CheckSummary[]; approved: boolean; status_label: string }) {
    const [q, setQ] = useState('');
    const groups = useMemo(() => {
        const s = q.trim().toLowerCase();
        const filtered = checks.filter((c) => !s || `${c.name} ${c.description ?? ''} ${c.category?.name ?? ''}`.toLowerCase().includes(s));
        const map = new Map<string, CheckSummary[]>();
        filtered.forEach((c) => map.set(c.category?.name ?? 'Other', [...(map.get(c.category?.name ?? 'Other') ?? []), c]));
        return [...map.entries()];
    }, [checks, q]);

    return (
        <PortalLayout title="Checks">
            <div className="mb-6 flex flex-wrap items-end justify-between gap-4">
                <div>
                    <h1 className="font-display text-2xl font-semibold">Run a check</h1>
                    <p className="text-sm text-ee-muted">Prices shown are your prices. You are charged only when a check completes.</p>
                </div>
                <label className="relative w-full sm:w-72">
                    <span className="sr-only">Search checks</span>
                    <Search className="absolute top-3 left-3 size-4 text-ee-faint" aria-hidden />
                    <Input className="pl-9" placeholder="Search checks" value={q} onChange={(e) => setQ(e.target.value)} />
                </label>
            </div>
            {!approved && <Alert tone="amber" title={`Your account is ${status_label.toLowerCase()}`}>Checks become available once your account is approved.</Alert>}
            {approved && groups.length === 0 && <EmptyState icon={Lock} title={q ? 'No checks match your search' : 'No checks available'}>{q ? 'Try a different search.' : 'Contact support to enable checks for your account.'}</EmptyState>}
            <div className="space-y-8">
                {groups.map(([category, list]) => (
                    <section key={category}>
                        <h2 className="mb-3 text-xs font-medium uppercase tracking-[0.2em] text-ee-faint">{category}</h2>
                        <ul className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                            {list.map((c) => (
                                <li key={c.slug}>
                                    {/* Angled card: the outer layer is the border colour, the inner layer sits 1px inside it. */}
                                    <Link href={`/checks/${c.slug}`} className="ee-angle group block h-full bg-ee-border p-px transition-colors hover:bg-ee-cyan/60 focus-visible:bg-ee-cyan">
                                        <div className="ee-angle-in flex h-full flex-col gap-3 bg-ee-surface p-5">
                                            <div className="flex items-start justify-between gap-3">
                                                <span className="flex size-10 items-center justify-center rounded-ee border border-ee-cyan/30 bg-ee-cyan/10 text-ee-cyan"><CheckIcon name={c.icon} /></span>
                                                <span className="font-display text-lg font-semibold">{c.price.formatted}</span>
                                            </div>
                                            <div>
                                                <p className="font-display font-semibold group-hover:text-ee-cyan">{c.name}</p>
                                                <p className="mt-1 text-sm text-ee-muted">{c.description}</p>
                                            </div>
                                        </div>
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    </section>
                ))}
            </div>
        </PortalLayout>
    );
}
