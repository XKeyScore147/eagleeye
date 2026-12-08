import { router } from '@inertiajs/react';
import { Pencil, ShieldCheck, Trash2 } from 'lucide-react';
import { useState } from 'react';
import PortalLayout from '@/Layouts/PortalLayout';
import InstallPrompt from '@/Components/InstallPrompt';
import { Alert, Badge, Button, Card, Checkbox, Field, Input, Modal, Textarea, statusTone } from '@/Components/ui';
import { api, apiError } from '@/lib/api';
import { formatDate } from '@/lib/format';

type Profile = { name: string; email: string; mobile: string; email_verified: boolean; mobile_verified: boolean; status: string; status_label: string; created_at: string };

export default function Account({ profile }: { profile: Profile }) {
    const [signOut, setSignOut] = useState<'idle' | 'busy' | 'done'>('idle');
    const [contact, setContact] = useState<'email' | 'sms' | null>(null);
    const [deleting, setDeleting] = useState(false);
    const [pw, setPw] = useState({ current_password: '', password: '' });
    const [pwState, setPwState] = useState<{ ok?: string; errors: Record<string, string> }>({ errors: {} });

    const changePassword = async () => {
        try {
            await api.post('/me/password', pw);
            setPwState({ ok: 'Password updated. Other devices were signed out.', errors: {} });
            setPw({ current_password: '', password: '' });
        } catch (e) {
            const err = apiError(e);
            setPwState({ errors: Object.keys(err.fields).length ? err.fields : { password: err.message } });
        }
    };

    return (
        <PortalLayout title="Profile & security">
            <InstallPrompt always />
            <div className="grid gap-6 lg:grid-cols-2">
                <Card title="Profile">
                    <dl className="space-y-3 text-sm">
                        <div className="flex justify-between gap-4"><dt className="text-ee-muted">Name</dt><dd>{profile.name}</dd></div>
                        <div className="flex justify-between gap-4"><dt className="text-ee-muted">Email</dt><dd className="flex items-center gap-2">{profile.email}{profile.email_verified && <Badge tone="green">Verified</Badge>}</dd></div>
                        <div className="flex justify-between gap-4"><dt className="text-ee-muted">Mobile</dt><dd className="flex items-center gap-2">{profile.mobile}{profile.mobile_verified && <Badge tone="green">Verified</Badge>}</dd></div>
                        <div className="flex justify-between gap-4"><dt className="text-ee-muted">Account status</dt><dd><Badge tone={statusTone(profile.status)}>{profile.status_label}</Badge></dd></div>
                        <div className="flex justify-between gap-4"><dt className="text-ee-muted">Member since</dt><dd>{formatDate(profile.created_at, false)}</dd></div>
                    </dl>
                    <div className="mt-4 flex flex-wrap gap-2">
                        <Button size="sm" variant="secondary" onClick={() => setContact('email')}><Pencil className="size-3.5" />Change email</Button>
                        <Button size="sm" variant="secondary" onClick={() => setContact('sms')}><Pencil className="size-3.5" />Change mobile</Button>
                    </div>
                    <p className="mt-2 text-xs text-ee-muted">Each new contact is confirmed with a one-time code.</p>
                </Card>
                <Card title="Change password">
                    <div className="space-y-4">
                        {pwState.ok && <Alert tone="green">{pwState.ok}</Alert>}
                        <Field label="Current password" htmlFor="cp" error={pwState.errors.current_password}><Input id="cp" type="password" autoComplete="current-password" value={pw.current_password} onChange={(e) => setPw({ ...pw, current_password: e.target.value })} /></Field>
                        <Field label="New password" htmlFor="np" error={pwState.errors.password} hint="At least 8 characters with letters and numbers."><Input id="np" type="password" autoComplete="new-password" value={pw.password} onChange={(e) => setPw({ ...pw, password: e.target.value })} /></Field>
                        <Button onClick={changePassword}>Update password</Button>
                    </div>
                </Card>
                <Card title="Other devices" className="lg:col-span-2">
                    <p className="text-sm text-ee-muted">Signed in on a phone or computer you no longer use? Sign out everywhere except this browser.</p>
                    <div className="mt-4 flex flex-wrap items-center gap-3">
                        <Button variant="secondary" loading={signOut === 'busy'} onClick={() => { setSignOut('busy'); api.post('/me/sessions/revoke-others').then(() => setSignOut('done')).catch(() => setSignOut('idle')); }}>Sign out other devices</Button>
                        {signOut === 'done' && <span className="flex items-center gap-1.5 text-sm text-ee-green"><ShieldCheck className="size-4" aria-hidden />Done. Other devices are signed out.</span>}
                    </div>
                </Card>
                <Card title="Delete account" className="lg:col-span-2">
                    <p className="text-sm text-ee-muted">Closes your account and signs you out everywhere. Your check history and wallet records are kept for our records. Any remaining balance is reviewed for a refund.</p>
                    <Button className="mt-4" variant="danger" onClick={() => setDeleting(true)}><Trash2 className="size-4" />Delete my account</Button>
                </Card>
            </div>
            {contact && <ChangeContact channel={contact} current={contact === 'email' ? profile.email : profile.mobile} onClose={() => setContact(null)} />}
            <DeleteAccount open={deleting} onClose={() => setDeleting(false)} />
        </PortalLayout>
    );
}

function ChangeContact({ channel, current, onClose }: { channel: 'email' | 'sms'; current: string; onClose: () => void }) {
    const label = channel === 'email' ? 'email' : 'mobile number';
    const [step, setStep] = useState<'enter' | 'code'>('enter');
    const [destination, setDestination] = useState('');
    const [code, setCode] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const send = async () => {
        setBusy(true); setError(null);
        try {
            await api.post('/me/contact-change', { channel, destination });
            setStep('code');
        } catch (e) {
            const err = apiError(e);
            setError(err.fields.destination ?? err.message);
        } finally { setBusy(false); }
    };
    const verify = async () => {
        setBusy(true); setError(null);
        try {
            await api.post('/me/contact-change/verify', { channel, code });
            onClose();
            router.reload({ only: ['profile'] });
        } catch (e) {
            const err = apiError(e);
            setError(err.fields.code ?? err.message);
        } finally { setBusy(false); }
    };

    return (
        <Modal open onClose={onClose} title={`Change ${label}`}
            footer={<>
                <Button variant="ghost" onClick={step === 'code' ? () => { setStep('enter'); setCode(''); setError(null); } : onClose}>{step === 'code' ? 'Back' : 'Cancel'}</Button>
                {step === 'enter'
                    ? <Button loading={busy} disabled={!destination.trim()} onClick={send}>Send code</Button>
                    : <Button loading={busy} disabled={code.trim().length < 4} onClick={verify}>Confirm</Button>}
            </>}>
            {step === 'enter' ? (
                <Field label={`New ${label}`} htmlFor="dest" error={error ?? undefined} hint={`Current: ${current}`}>
                    <Input id="dest" autoFocus type={channel === 'email' ? 'email' : 'tel'} inputMode={channel === 'email' ? 'email' : 'tel'} autoComplete={channel === 'email' ? 'email' : 'tel'}
                        value={destination} onChange={(e) => setDestination(e.target.value)} onKeyDown={(e) => e.key === 'Enter' && destination.trim() && send()} />
                </Field>
            ) : (
                <Field label="Code" htmlFor="code" error={error ?? undefined} hint={`We sent a code to ${destination}. Your ${label} changes once you enter it.`}>
                    <Input id="code" autoFocus inputMode="numeric" autoComplete="one-time-code" className="font-mono tracking-widest"
                        value={code} onChange={(e) => setCode(e.target.value.replace(/\D/g, ''))} onKeyDown={(e) => e.key === 'Enter' && verify()} />
                </Field>
            )}
        </Modal>
    );
}

function DeleteAccount({ open, onClose }: { open: boolean; onClose: () => void }) {
    const [password, setPassword] = useState('');
    const [reason, setReason] = useState('');
    const [confirm, setConfirm] = useState(false);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const submit = async () => {
        setBusy(true); setError(null);
        try {
            await api.post('/me/delete', { password, reason: reason || null, confirm });
            window.location.href = '/login';
        } catch (e) {
            const err = apiError(e);
            setError(err.fields.password ?? err.message);
            setBusy(false);
        }
    };

    return (
        <Modal open={open} onClose={onClose} title="Delete your account?"
            footer={<>
                <Button variant="ghost" onClick={onClose}>Cancel</Button>
                <Button variant="danger" loading={busy} disabled={!password || !confirm} onClick={submit}>Delete account</Button>
            </>}>
            <div className="space-y-4">
                <Alert tone="rose">You will be signed out and won't be able to sign in again. To use EagleEye later you'll need to apply again.</Alert>
                <Field label="Your password" htmlFor="delpw" error={error ?? undefined} required>
                    <Input id="delpw" type="password" autoComplete="current-password" value={password} onChange={(e) => setPassword(e.target.value)} />
                </Field>
                <Field label="Why are you leaving? (optional)" htmlFor="delreason">
                    <Textarea id="delreason" rows={2} value={reason} onChange={(e) => setReason(e.target.value)} />
                </Field>
                <Checkbox id="delconfirm" label="I understand my account will be closed" checked={confirm} onChange={setConfirm} />
            </div>
        </Modal>
    );
}
