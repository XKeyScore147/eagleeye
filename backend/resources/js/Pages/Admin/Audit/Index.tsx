import { router } from '@inertiajs/react';
import { Fragment, useState } from 'react';
import AdminLayout from '@/Layouts/AdminLayout';
import { Button, Card, Input, Mono, Pagination, Select, Table, Td, FilterPanel } from '@/Components/ui';
import { formatDate } from '@/lib/format';
import { Paginated } from '@/types';

type Ev = { id: number; action: string; actor: string; actor_type: string; subject: string | null; user_id: number | null; context: Record<string, unknown> | null; ip: string | null; at: string };

export default function Index({ filters, groups, events }: { filters: { group?: string; user?: string; action?: string }; groups: string[]; events: Paginated<Ev> }) {
    const [f, setF] = useState(filters);
    const [open, setOpen] = useState<number | null>(null);
    const apply = () => router.get('/admin/audit', Object.fromEntries(Object.entries(f).filter(([, v]) => v)), { preserveState: true, replace: true });
    return (
        <AdminLayout title="Audit log">
            <Card>
                <FilterPanel active={Object.values(filters).filter(Boolean).length}>
                <form onSubmit={(e) => { e.preventDefault(); apply(); }} className="flex flex-wrap gap-3">
                    <Select className="w-full sm:w-44" value={f.group ?? ''} onChange={(e) => setF({ ...f, group: e.target.value })} aria-label="Group"><option value="">All areas</option>{groups.map((g) => <option key={g} value={g}>{g}</option>)}</Select>
                    <Input className="w-full sm:w-56" placeholder="Action contains…" value={f.action ?? ''} onChange={(e) => setF({ ...f, action: e.target.value })} aria-label="Action" />
                    <Input className="w-full sm:w-32" placeholder="User ID" inputMode="numeric" value={f.user ?? ''} onChange={(e) => setF({ ...f, user: e.target.value })} aria-label="User ID" />
                    <Button type="submit">Filter</Button>
                </form>
                </FilterPanel>
                <p className="mb-3 text-xs text-ee-muted">Audit entries are append-only. Context is stored without secrets, OTPs or document contents.</p>
                <Table head={['When', 'Action', 'Actor', 'Subject', 'User', 'IP']}>
                    {events.data.map((e) => (
                        <Fragment key={e.id}>
                            <tr className="cursor-pointer hover:bg-ee-raised/40" onClick={() => setOpen(open === e.id ? null : e.id)}>
                                <Td className="whitespace-nowrap text-xs">{formatDate(e.at)}</Td>
                                <Td mono>{e.action}</Td>
                                <Td>{e.actor}</Td>
                                <Td className="text-xs">{e.subject ?? '—'}</Td>
                                <Td>{e.user_id ? `#${e.user_id}` : '—'}</Td>
                                <Td mono>{e.ip ?? '—'}</Td>
                            </tr>
                            {open === e.id && e.context && (
                                <tr key={`${e.id}-ctx`}><td colSpan={6} className="bg-ee-bg px-4 py-3"><pre className="overflow-x-auto font-mono text-xs text-ee-muted">{JSON.stringify(e.context, null, 2)}</pre></td></tr>
                            )}
                        </Fragment>
                    ))}
                </Table>
                {events.data.length === 0 && <p className="py-6 text-center text-sm text-ee-muted"><Mono>No entries</Mono></p>}
                <Pagination links={events.links} />
            </Card>
        </AdminLayout>
    );
}
