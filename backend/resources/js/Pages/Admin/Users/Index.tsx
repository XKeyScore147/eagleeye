import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import AdminLayout from '@/Layouts/AdminLayout';
import { Badge, Card, Input, Pagination, Select, Table, Td, statusTone } from '@/Components/ui';
import { formatDate } from '@/lib/format';
import { Paginated } from '@/types';

type Row = { id: number; name: string; email: string; mobile: string; status: string; status_label: string; available: string; created_at: string };

export default function Index({ filters, users }: { filters: { q?: string; status?: string }; users: Paginated<Row> }) {
    const [q, setQ] = useState(filters.q ?? '');
    const go = (p: Record<string, string>) => router.get('/admin/users', { ...filters, ...p }, { preserveState: true, replace: true });
    return (
        <AdminLayout title="Users">
            <Card>
                <div className="mb-4 flex flex-wrap gap-3">
                    <form onSubmit={(e) => { e.preventDefault(); go({ q }); }} className="flex-1"><Input placeholder="Search by name, email, mobile or user ID" value={q} onChange={(e) => setQ(e.target.value)} /></form>
                    <Select className="w-52" value={filters.status ?? ''} onChange={(e) => go({ status: e.target.value })} aria-label="Status">
                        <option value="">All statuses</option>
                        {['incomplete', 'pending_approval', 'more_info_required', 'approved', 'rejected', 'suspended'].map((s) => <option key={s} value={s}>{s.replace(/_/g, ' ')}</option>)}
                    </Select>
                </div>
                <Table head={['User', 'Mobile', 'Status', 'Available', 'Joined']}>
                    {users.data.map((u) => (
                        <tr key={u.id} className="hover:bg-ee-raised/40">
                            <Td><Link href={`/admin/users/${u.id}`} className="font-medium hover:text-ee-cyan">{u.name}</Link><span className="block text-xs text-ee-muted">#{u.id} · {u.email}</span></Td>
                            <Td mono>{u.mobile}</Td>
                            <Td><Badge tone={statusTone(u.status)}>{u.status_label}</Badge></Td>
                            <Td className="font-display">{u.available}</Td>
                            <Td>{formatDate(u.created_at, false)}</Td>
                        </tr>
                    ))}
                </Table>
                <Pagination links={users.links} />
            </Card>
        </AdminLayout>
    );
}
