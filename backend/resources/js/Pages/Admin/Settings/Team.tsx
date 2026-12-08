import { router, useForm, usePage } from '@inertiajs/react';
import { Phone, ShieldCheck, UserPlus } from 'lucide-react';
import { useState } from 'react';
import AdminLayout from '@/Layouts/AdminLayout';
import SettingsTabs from '@/Components/SettingsTabs';
import { Alert, Badge, Button, Card, Field, Input, Modal, Select, Table, Td } from '@/Components/ui';
import { formatDate } from '@/lib/format';
import { adminApi, apiError } from '@/lib/api';

type Staff = { id: number; name: string; email: string; mobile: string | null; role: string; active: boolean; mfa: boolean; last_login_at: string | null; me: boolean };
type Role = { value: string; label: string; description: string };
type Mode = 'off' | 'email' | 'whatsapp' | 'authenticator';
type TwoFactor = { mode: Mode; can_change: boolean; email_problem: string | null; whatsapp_problem: string | null; my_mobile: string | null };

const MODES: { value: Mode; label: string; description: string }[] = [
    { value: 'off', label: 'Off', description: 'Password only. Simplest, but a leaked password is enough to get in.' },
    { value: 'email', label: 'Email code', description: 'A 6-digit code is emailed to the staff member at every sign-in.' },
    { value: 'whatsapp', label: 'WhatsApp code', description: 'A 6-digit code on WhatsApp. Staff without a mobile number get it by email.' },
    { value: 'authenticator', label: 'Authenticator app', description: 'Google Authenticator, 1Password etc. Strongest; each person sets it up once.' },
];

function TwoFactorCard({ tf }: { tf: TwoFactor }) {
    const [mode, setMode] = useState<Mode>(tf.mode);
    const [code, setCode] = useState('');
    const [sentTo, setSentTo] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);
    const usesCode = mode === 'email' || mode === 'whatsapp';
    const problem = mode === 'email' ? tf.email_problem : mode === 'whatsapp' ? (tf.my_mobile ? tf.whatsapp_problem : null) : null;
    const changed = mode !== tf.mode;

    const pick = (m: Mode) => { setMode(m); setCode(''); setSentTo(null); setError(null); };
    const sendTest = async () => {
        setBusy(true); setError(null);
        try {
            const { data } = await adminApi.post('/admin/team/two-factor/test', { mode });
            setSentTo(data.data.destination);
        } catch (e) { setError(apiError(e).message); } finally { setBusy(false); }
    };
    const save = () => {
        if (mode === 'off' && !window.confirm('Turn off two-factor sign-in for all staff? Anyone with a staff password can then sign in.')) return;
        setSaving(true);
        router.post('/admin/team/two-factor', { mode, code }, {
            preserveScroll: true,
            onError: (errs) => setError(errs.code ?? errs.mode ?? 'Could not save.'),
            onSuccess: () => { setCode(''); setSentTo(null); setError(null); },
            onFinish: () => setSaving(false),
        });
    };

    return (
        <Card title={<span className="flex items-center gap-2"><ShieldCheck className="size-4 text-ee-cyan" />Staff two-factor sign-in</span>} className="mb-6">
            {!tf.can_change && <p className="mb-3 text-sm text-ee-muted">Only a super admin can change this.</p>}
            <div className="grid gap-2 sm:grid-cols-2" role="radiogroup" aria-label="Staff two-factor sign-in">
                {MODES.map((m) => (
                    <label key={m.value} className={`flex cursor-pointer gap-3 rounded-ee border p-3 text-sm ${mode === m.value ? 'border-ee-cyan bg-ee-cyan/5' : 'border-ee-border'} ${tf.can_change ? '' : 'pointer-events-none opacity-70'}`}>
                        <input type="radio" name="tfmode" className="mt-1 accent-[var(--color-ee-cyan)]" checked={mode === m.value} disabled={!tf.can_change} onChange={() => pick(m.value)} />
                        <span><span className="font-medium">{m.label}</span>{tf.mode === m.value && <span className="ml-2 text-xs text-ee-cyan">current</span>}<span className="block text-ee-muted">{m.description}</span></span>
                    </label>
                ))}
            </div>
            {tf.can_change && changed && (
                <div className="mt-4 space-y-3">
                    {mode === 'whatsapp' && !tf.my_mobile && <Alert tone="amber">Add your own mobile number first (Mobile button on your row below), so you can receive the test code on WhatsApp.</Alert>}
                    {problem && <Alert tone="amber">{problem}</Alert>}
                    {usesCode && (
                        <>
                            <p className="text-sm text-ee-muted">To make sure nobody gets locked out, we send you a test code first. Enter it to switch.</p>
                            <div className="flex flex-wrap items-end gap-2">
                                <Button variant="secondary" loading={busy} disabled={!!problem || (mode === 'whatsapp' && !tf.my_mobile)} onClick={sendTest}>{sentTo ? 'Send again' : 'Send test code'}</Button>
                                {sentTo && (
                                    <Field label={<>Code sent to <span className="font-mono">{sentTo}</span></>} htmlFor="tfcode">
                                        <Input id="tfcode" inputMode="numeric" autoComplete="one-time-code" maxLength={6} value={code} onChange={(e) => setCode(e.target.value)} className="w-36 font-mono tracking-widest" />
                                    </Field>
                                )}
                            </div>
                        </>
                    )}
                    {mode === 'authenticator' && <p className="text-sm text-ee-muted">Staff who haven't set up an authenticator app (including you) are asked to scan a QR code at their next sign-in.</p>}
                    {error && <Alert tone="rose">{error}</Alert>}
                    <div className="flex gap-2">
                        <Button loading={saving} disabled={usesCode && code.length < 6} onClick={save}>Save</Button>
                        <Button variant="ghost" onClick={() => pick(tf.mode)}>Cancel</Button>
                    </div>
                </div>
            )}
        </Card>
    );
}

export default function Team({ admins, roles, two_factor }: { admins: Staff[]; roles: Role[]; two_factor: TwoFactor }) {
    const { errors } = usePage<{ errors: Record<string, string> }>().props;
    const [adding, setAdding] = useState(false);
    const add = useForm({ name: '', email: '', mobile: '', role: roles[1]?.value ?? 'account_reviewer', password: '' });
    const [mobileFor, setMobileFor] = useState<Staff | null>(null);
    const mobileForm = useForm({ mobile: '' });
    const openMobile = (a: Staff) => { mobileForm.setData('mobile', a.mobile ?? ''); mobileForm.clearErrors(); setMobileFor(a); };
    const mode = two_factor.mode;
    const tfBadge = (a: Staff) => {
        if (mode === 'off') return <Badge tone="neutral" icon={false}>Off</Badge>;
        if (mode === 'email') return <Badge tone="green">Email code</Badge>;
        if (mode === 'whatsapp') return a.mobile ? <Badge tone="green">WhatsApp code</Badge> : <Badge tone="amber">Email (no mobile)</Badge>;
        return a.mfa ? <Badge tone="green">App set up</Badge> : <Badge tone="amber">At next sign-in</Badge>;
    };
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
            <TwoFactorCard key={two_factor.mode} tf={two_factor} />
            <Card title="Admin team" actions={<Button size="sm" onClick={() => { add.reset(); add.clearErrors(); setAdding(true); }}><UserPlus className="size-4" />Add staff</Button>}>
                <Table head={['Name', 'Role', 'Two-factor', 'Last sign-in', 'Status', '']}>
                    {admins.map((a) => (
                        <tr key={a.id} className={a.active ? '' : 'opacity-60'}>
                            <Td><span className="font-medium">{a.name}</span>{a.me && <span className="ml-2 text-xs text-ee-cyan">you</span>}<span className="block text-xs text-ee-muted">{a.email}</span>{a.mobile && <span className="block font-mono text-xs text-ee-muted">{a.mobile}</span>}</Td>
                            <Td>
                                <Select aria-label={`Role for ${a.name}`} value={a.role} disabled={a.me} onChange={(e) => update(a, { role: e.target.value }, `Change ${a.name}'s role to ${label(e.target.value)}?`)} className="w-44">
                                    {roles.map((r) => <option key={r.value} value={r.value}>{r.label}</option>)}
                                </Select>
                            </Td>
                            <Td>{tfBadge(a)}</Td>
                            <Td className="text-xs">{a.last_login_at ? formatDate(a.last_login_at) : 'Never'}</Td>
                            <Td>{a.active ? <Badge tone="green" icon={false}>Active</Badge> : <Badge tone="neutral" icon={false}>Deactivated</Badge>}</Td>
                            <Td>
                                <div className="flex flex-wrap justify-end gap-1">
                                    <Button size="sm" variant="ghost" onClick={() => openMobile(a)}><Phone className="size-3.5" />Mobile</Button>
                                {!a.me && (
                                    <>
                                        <Button size="sm" variant="ghost" onClick={() => act(`/admin/team/${a.id}/password`, `Set a new password for ${a.name}? Their current password stops working.`)}>New password</Button>
                                        {a.mfa && mode === 'authenticator' && <Button size="sm" variant="ghost" onClick={() => act(`/admin/team/${a.id}/mfa-reset`, `Reset two-factor sign-in for ${a.name} (e.g. lost phone)?`)}>Reset 2FA</Button>}
                                        <Button size="sm" variant={a.active ? 'danger' : 'secondary'} onClick={() => update(a, { active: !a.active }, a.active ? `Deactivate ${a.name}? They are signed out and cannot sign in.` : `Reactivate ${a.name}?`)}>{a.active ? 'Deactivate' : 'Reactivate'}</Button>
                                    </>
                                )}
                                </div>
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
                    <Field label="Mobile" htmlFor="tm" error={add.errors.mobile} hint="Optional. Used for WhatsApp sign-in codes."><Input id="tm" type="tel" value={add.data.mobile} onChange={(e) => add.setData('mobile', e.target.value)} /></Field>
                    <Field label="Role" htmlFor="tr" error={add.errors.role} hint={roles.find((r) => r.value === add.data.role)?.description}>
                        <Select id="tr" value={add.data.role} onChange={(e) => add.setData('role', e.target.value)}>{roles.map((r) => <option key={r.value} value={r.value}>{r.label}</option>)}</Select>
                    </Field>
                    <Field label="Password" htmlFor="tp" error={add.errors.password} hint="At least 12 characters with letters and numbers. Leave empty to generate one (shown once)."><Input id="tp" type="text" autoComplete="off" value={add.data.password} onChange={(e) => add.setData('password', e.target.value)} /></Field>
                </div>
            </Modal>

            <Modal open={!!mobileFor} onClose={() => setMobileFor(null)} title={`Mobile for ${mobileFor?.name ?? ''}`} footer={<><Button variant="ghost" onClick={() => setMobileFor(null)}>Cancel</Button><Button loading={mobileForm.processing} onClick={() => mobileFor && mobileForm.put(`/admin/team/${mobileFor.id}/mobile`, { preserveScroll: true, onSuccess: () => setMobileFor(null) })}>Save</Button></>}>
                <Field label="Mobile number" htmlFor="mm" error={mobileForm.errors.mobile} hint="WhatsApp sign-in codes go here. Leave empty to remove; codes then go by email.">
                    <Input id="mm" type="tel" autoFocus value={mobileForm.data.mobile} onChange={(e) => mobileForm.setData('mobile', e.target.value)} />
                </Field>
            </Modal>
        </AdminLayout>
    );
}
