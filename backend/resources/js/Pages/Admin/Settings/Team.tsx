import { router, useForm, usePage } from '@inertiajs/react';
import { UserPlus } from 'lucide-react';
import { useState } from 'react';
import AdminLayout from '@/Layouts/AdminLayout';
import SettingsTabs from '@/Components/SettingsTabs';
import { Alert, Badge, Button, Card, Field, Input, Modal, Select, Table, Td } from '@/Components/ui';
import { formatDate } from '@/lib/format';

type Staff = { id: number; name: string; email: string; role: string; active: boolean; mfa: boolean; last_login_at: string | null; me: boolean };
type Role = { value: string; label: string; description: string };

export default function Team({ admins, roles, mfa_required }: { admins: Staff[]; roles: Role[]; mfa_required: boolean }) {
    const { errors } = usePage<{ errors: Record<string, string> }>().props;
    const [adding, setAdding] = useState(false);
    const add = useForm({ name: '', email: '', role: roles[1]?.value ?? 'account_reviewer', password: '' });
    const label = (r: string) => roles.find((x) => x.value === r)?.label ?? r;
    const update = (a: Staff, data: Partial<{ role: string; active: boolean }>, msg?: string) => {
        if (msg && !window.confirm(msg)) return;
        router.put(`/admin/team/${a.id}`, { role: a.role, active: a.active, ...data }, { preserveScroll: true });
    };
    const act = (url: string, msg: string) => window.confirm(msg) && router.post(url, {}, { preserveScroll: true });

    return (
        <AdminLayout title="Settings">
            <SettingsTabs />
            {errors.team && <div className="mb-4"><Alert tone="rose">{errors.team}</Alert></div>}
            <Card title="Admin team" actions={<Button size="sm" onClick={() => { add.reset(); add.clearErrors(); setAdding(true); }}><UserPlus className="size-4" />Add staff</Button>}>
                <Table head={['Name', 'Role', 'Two-factor', 'Last sign-in', 'Status', '']}>
                    {admins.map((a) => (
                        <tr key={a.id} className={a.active ? '' : 'opacity-60'}>
                            <Td><span className="font-medium">{a.name}</span>{a.me && <span className="ml-2 text-xs text-ee-cyan">you</span>}<span className="block text-xs text-ee-muted">{a.email}</span></Td>
                            <Td>
                                <Select aria-label={`Role for ${a.name}`} value={a.role} disabled={a.me} onChange={(e) => update(a, { role: e.target.value }, `Change ${a.name}'s role to ${label(e.target.value)}?`)} className="w-44">
                                    {roles.map((r) => <option key={r.value} value={r.value}>{r.label}</option>)}
                                </Select>
                            </Td>
                            <Td>{a.mfa ? <Badge tone="green">Set up</Badge> : <Badge tone="amber">{mfa_required ? 'At next sign-in' : 'Off'}</Badge>}</Td>
                            <Td className="text-xs">{a.last_login_at ? formatDate(a.last_login_at) : 'Never'}</Td>
                            <Td>{a.active ? <Badge tone="green" icon={false}>Active</Badge> : <Badge tone="neutral" icon={false}>Deactivated</Badge>}</Td>
                            <Td>
                                {!a.me && (
                                    <div className="flex flex-wrap justify-end gap-1">
                                        <Button size="sm" variant="ghost" onClick={() => act(`/admin/team/${a.id}/password`, `Set a new password for ${a.name}? Their current password stops working.`)}>New password</Button>
                                        {a.mfa && <Button size="sm" variant="ghost" onClick={() => act(`/admin/team/${a.id}/mfa-reset`, `Reset two-factor sign-in for ${a.name} (e.g. lost phone)?`)}>Reset 2FA</Button>}
                                        <Button size="sm" variant={a.active ? 'danger' : 'secondary'} onClick={() => update(a, { active: !a.active }, a.active ? `Deactivate ${a.name}? They are signed out and cannot sign in.` : `Reactivate ${a.name}?`)}>{a.active ? 'Deactivate' : 'Reactivate'}</Button>
                                    </div>
                                )}
                            </Td>
                        </tr>
                    ))}
                </Table>
            </Card>
            <Card title="What each role can do" className="mt-6">
                <dl className="grid gap-3 text-sm sm:grid-cols-2">
                    {roles.map((r) => <div key={r.value}><dt className="font-medium">{r.label}</dt><dd className="text-ee-muted">{r.description}</dd></div>)}
                </dl>
            </Card>

            <Modal open={adding} onClose={() => setAdding(false)} title="Add staff" footer={<><Button variant="ghost" onClick={() => setAdding(false)}>Cancel</Button><Button loading={add.processing} onClick={() => add.post('/admin/team', { preserveScroll: true, onSuccess: () => setAdding(false) })}>Add</Button></>}>
                <div className="space-y-4">
                    <Field label="Name" htmlFor="tn" error={add.errors.name} required><Input id="tn" value={add.data.name} onChange={(e) => add.setData('name', e.target.value)} /></Field>
                    <Field label="Work email" htmlFor="te" error={add.errors.email} required><Input id="te" type="email" value={add.data.email} onChange={(e) => add.setData('email', e.target.value)} /></Field>
                    <Field label="Role" htmlFor="tr" error={add.errors.role} hint={roles.find((r) => r.value === add.data.role)?.description}>
                        <Select id="tr" value={add.data.role} onChange={(e) => add.setData('role', e.target.value)}>{roles.map((r) => <option key={r.value} value={r.value}>{r.label}</option>)}</Select>
                    </Field>
                    <Field label="Password" htmlFor="tp" error={add.errors.password} hint="At least 12 characters with letters and numbers. Leave empty to generate one (shown once)."><Input id="tp" type="text" autoComplete="off" value={add.data.password} onChange={(e) => add.setData('password', e.target.value)} /></Field>
                </div>
            </Modal>
        </AdminLayout>
    );
}
