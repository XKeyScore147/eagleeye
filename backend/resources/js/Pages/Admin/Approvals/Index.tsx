import { Link, router } from '@inertiajs/react';
import { Inbox, Settings2 } from 'lucide-react';
import { useState } from 'react';
import AdminLayout from '@/Layouts/AdminLayout';
import { Badge, Card, EmptyState, Input, LinkButton, Pagination, Table, Tabs, Td, statusTone } from '@/Components/ui';
import { formatDate } from '@/lib/format';
import { Paginated } from '@/types';

type Row = { id: number; name: string; email: string; mobile: string; status: string; status_label: string; id_type: string | null; submitted_at: string | null; submission_count: number };

export default function Index({ filters, counts, applications }: { filters: { status: string; q?: string }; counts: Record<string, number>; applications: Paginated<Row> }) {
    const [q, setQ] = useState(filters.q ?? '');
    const go = (params: Record<string, string>) => router.get('/admin/approvals', { ...filters, ...params }, { preserveState: true, replace: true });
    const tabs = [
        { value: 'pending_approval', label: <>Pending <span className="text-ee-faint">{counts.pending_approval ?? 0}</span></> },
        { value: 'more_info_required', label: <>More info <span className="text-ee-faint">{counts.more_info_required ?? 0}</span></> },
        { value: 'incomplete', label: <>Incomplete <span className="text-ee-faint">{counts.incomplete ?? 0}</span></> },
        { value: 'approved', label: 'Approved' }, { value: 'rejected', label: 'Rejected' }, { value: 'suspended', label: 'Suspended' }, { value: 'all', label: 'All' },
    ];
    return (
        <AdminLayout title="Approvals" actions={<LinkButton href="/admin/approvals/id-types" variant="secondary"><Settings2 className="size-4" />ID types</LinkButton>}>
            <Card>
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <Tabs value={filters.status} onChange={(v) => go({ status: v })} tabs={tabs} />
                    <form onSubmit={(e) => { e.preventDefault(); go({ q }); }}><Input placeholder="Search name, email, mobile" value={q} onChange={(e) => setQ(e.target.value)} className="w-64" /></form>
                </div>
                <div className="mt-4">
                    <Table head={['Applicant', 'ID type', 'Submitted', 'Status', '']} empty={applications.data.length === 0 && <EmptyState icon={Inbox} title="No applications here" />}>
                        {applications.data.map((a) => (
                            <tr key={a.id} className="hover:bg-ee-raised/40">
                                <Td><Link href={`/admin/approvals/${a.id}`} className="font-medium hover:text-ee-cyan">{a.name}</Link><span className="block text-xs text-ee-muted">{a.email} · {a.mobile}</span></Td>
                                <Td>{a.id_type ?? '—'}</Td>
                                <Td>{formatDate(a.submitted_at)}{a.submission_count > 1 && <span className="block text-xs text-ee-amber">Resubmission #{a.submission_count}</span>}</Td>
                                <Td><Badge tone={statusTone(a.status)}>{a.status_label}</Badge></Td>
                                <Td className="text-right"><Link href={`/admin/approvals/${a.id}`} className="text-xs text-ee-cyan hover:underline">Review</Link></Td>
                            </tr>
                        ))}
                    </Table>
                    <Pagination links={applications.links} />
                </div>
            </Card>
        </AdminLayout>
    );
}
