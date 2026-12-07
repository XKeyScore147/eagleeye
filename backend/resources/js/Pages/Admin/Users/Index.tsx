import { Link, router, useForm } from '@inertiajs/react';
import { Check, Download, UserPlus, X } from 'lucide-react';
import { useState } from 'react';
import AdminLayout from '@/Layouts/AdminLayout';
import { Badge, Button, Card, Checkbox, Field, Input, Modal, Pagination, Select, Table, Td, statusTone } from '@/Components/ui';
import { formatDate } from '@/lib/format';
import { Paginated } from '@/types';

type Row = { id: number; name: string; email: string; mobile: string; status: string; status_label: string; available: string; created_at: string; email_verified: boolean; mobile_verified: boolean; deleted_at: string | null };
type Filters = { q?: string; status?: string; verified?: string };

const STATUSES: [string, string][] = [['', 'All'], ['pending_approval', 'Waiting for approval'], ['more_info_required', 'More info'], ['incomplete', 'Incomplete'], ['approved', 'Approved'], ['suspended', 'Suspended'], ['rejected', 'Rejected'], ['deleted', 'Deleted']];

const Tick = ({ ok, label }: { ok: boolean; label: string }) => (
    <span className={ok ? 'text-ee-green' : 'text-ee-amber'} title={`${label} ${ok ? 'verified' : 'not verified'}`}>
        {ok ? <Check className="inline size-3.5" aria-hidden /> : <X className="inline size-3.5" aria-hidden />}<span className="sr-only">{ok ? 'verified' : 'not verified'}</span>
    </span>
);

export default function Index({ filters, users, counts, can_manage }: { filters: Filters; users: Paginated<Row>; counts: Record<string, number>; can_manage: boolean }) {
    const [q, setQ] = useState(filters.q ?? '');
    const [adding, setAdding] = useState(false);
    const go = (p: Filters) => router.get('/admin/users', { ...filters, ...p }, { preserveState: true, replace: true });
    const total = Object.entries(counts).filter(([k]) => k !== 'deleted').reduce((a, [, b]) => a + b, 0);
    const add = useForm({ name: '', email: '', mobile: '+91', password: '', approve: true, contacts_verified: true, note: '' });
    const exportUrl = `/admin/users/export?${new URLSearchParams(Object.entries(filters).filter(([, v]) => v) as [string, string][]).toString()}`;

    return (
        <AdminLayout title="Users" actions={can_manage && (
            <div className="flex gap-2">
                <a href={exportUrl} className="inline-flex h-9 items-center gap-1.5 rounded-ee border border-ee-border px-3 text-sm text-ee-muted hover:text-ee-text"><Download className="size-4" />Export CSV</a>
                <Button size="sm" onClick={() => { add.reset(); add.clearErrors(); setAdding(true); }}><UserPlus className="size-4" />Add customer</Button>
            </div>
        )}>
            <div className="mb-4 flex flex-wrap gap-1" role="tablist" aria-label="Status">
                {STATUSES.map(([v, label]) => {
                    const n = v ? counts[v] ?? 0 : total;
                    const active = (filters.status ?? '') === v;
                    return (
                        <button key={v} role="tab" aria-selected={active} onClick={() => go({ status: v })}
                            className={`rounded-full border px-3 py-1 text-sm ${active ? 'border-ee-cyan bg-ee-cyan/10 text-ee-cyan' : 'border-ee-border text-ee-muted hover:text-ee-text'}`}>
                            {label} <span className="text-xs opacity-70">{n}</span>
                        </button>
                    );
                })}
            </div>
            <Card>
                <div className="mb-4 flex flex-wrap gap-3">
                    <form onSubmit={(e) => { e.preventDefault(); go({ q }); }} className="flex-1"><Input placeholder="Search by name, email, mobile or user ID" value={q} onChange={(e) => setQ(e.target.value)} aria-label="Search users" /></form>
                    <Select className="w-56" value={filters.verified ?? ''} onChange={(e) => go({ verified: e.target.value })} aria-label="Contact verification">
                        <option value="">Any contact status</option>
                        <option value="unverified">Email or mobile not verified</option>
                    </Select>
                </div>
                <Table head={['User', 'Mobile', 'Status', 'Available', 'Joined']} empty={users.data.length === 0 ? <p className="p-6 text-center text-sm text-ee-muted">No users match.</p> : undefined}>
                    {users.data.map((u) => (
                        <tr key={u.id} className="hover:bg-ee-raised/40">
                            <Td><Link href={`/admin/users/${u.id}`} className="font-medium hover:text-ee-cyan">{u.name}</Link><span className="block text-xs text-ee-muted">#{u.id} · {u.email} <Tick ok={u.email_verified} label="Email" /></span></Td>
                            <Td mono>{u.mobile} <Tick ok={u.mobile_verified} label="Mobile" /></Td>
                            <Td>{u.deleted_at ? <Badge tone="rose">Deleted</Badge> : <Badge tone={statusTone(u.status)}>{u.status_label}</Badge>}</Td>
                            <Td className="font-display">{u.available}</Td>
                            <Td>{formatDate(u.created_at, false)}</Td>
                        </tr>
                    ))}
                </Table>
                <Pagination links={users.links} />
            </Card>

            <Modal open={adding} onClose={() => setAdding(false)} title="Add customer" footer={<>
                <Button variant="ghost" onClick={() => setAdding(false)}>Cancel</Button>
                <Button loading={add.processing} onClick={() => add.post('/admin/users', { onSuccess: () => setAdding(false) })}>Create customer</Button>
            </>}>
                <div className="grid gap-4 sm:grid-cols-2">
                    <div className="sm:col-span-2"><Field label="Full name" htmlFor="n" error={add.errors.name} required><Input id="n" value={add.data.name} onChange={(e) => add.setData('name', e.target.value)} /></Field></div>
                    <Field label="Email" htmlFor="e" error={add.errors.email} required><Input id="e" type="email" value={add.data.email} onChange={(e) => add.setData('email', e.target.value)} /></Field>
                    <Field label="Mobile (with country code)" htmlFor="m" error={add.errors.mobile} required><Input id="m" inputMode="tel" value={add.data.mobile} onChange={(e) => add.setData('mobile', e.target.value)} /></Field>
                    <div className="sm:col-span-2"><Field label="Password" htmlFor="p" error={add.errors.password} hint="Leave empty to generate one; it is shown to you once."><Input id="p" type="text" autoComplete="off" value={add.data.password} onChange={(e) => add.setData('password', e.target.value)} /></Field></div>
                    <div className="space-y-2 sm:col-span-2">
                        <Checkbox id="cv" label="I have confirmed the email and mobile (mark both verified)" checked={add.data.contacts_verified} onChange={(v) => add.setData('contacts_verified', v)} />
                        <Checkbox id="ap" label="Approve now (they can run checks once the wallet is funded)" checked={add.data.approve} onChange={(v) => add.setData('approve', v)} />
                    </div>
                    <div className="sm:col-span-2"><Field label="Internal note (optional)" htmlFor="nt" error={add.errors.note}><Input id="nt" value={add.data.note} onChange={(e) => add.setData('note', e.target.value)} /></Field></div>
                </div>
            </Modal>
        </AdminLayout>
    );
}
