import { Laptop, ShieldCheck, Smartphone } from 'lucide-react';
import { useEffect, useState } from 'react';
import PortalLayout from '@/Layouts/PortalLayout';
import InstallPrompt from '@/Components/InstallPrompt';
import { Alert, Badge, Button, Card, Field, Input, statusTone } from '@/Components/ui';
import { api, apiError } from '@/lib/api';
import { formatDate } from '@/lib/format';

type Profile = { name: string; email: string; mobile: string; email_verified: boolean; mobile_verified: boolean; status: string; status_label: string; created_at: string };
type Session = { id: number; client: string; device_name: string; ip_address: string; created_at: string; current: boolean };

export default function Account({ profile }: { profile: Profile }) {
    const [sessions, setSessions] = useState<Session[]>([]);
    const [pw, setPw] = useState({ current_password: '', password: '' });
    const [pwState, setPwState] = useState<{ ok?: string; errors: Record<string, string> }>({ errors: {} });

    const loadSessions = () => api.get('/me/sessions').then((r) => setSessions(r.data.data)).catch(() => {});
    useEffect(() => { loadSessions(); }, []);

    const changePassword = async () => {
        try {
            await api.post('/me/password', pw);
            setPwState({ ok: 'Password updated. Other devices were signed out.', errors: {} });
            setPw({ current_password: '', password: '' });
            loadSessions();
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
                    <p className="mt-4 text-xs text-ee-muted">To change your email or mobile number, or to delete your account, use Profile & security in the EagleEye app. Each new contact is verified with a one-time code.</p>
                </Card>
                <Card title="Change password">
                    <div className="space-y-4">
                        {pwState.ok && <Alert tone="green">{pwState.ok}</Alert>}
                        <Field label="Current password" htmlFor="cp" error={pwState.errors.current_password}><Input id="cp" type="password" autoComplete="current-password" value={pw.current_password} onChange={(e) => setPw({ ...pw, current_password: e.target.value })} /></Field>
                        <Field label="New password" htmlFor="np" error={pwState.errors.password} hint="At least 8 characters with letters and numbers."><Input id="np" type="password" autoComplete="new-password" value={pw.password} onChange={(e) => setPw({ ...pw, password: e.target.value })} /></Field>
                        <Button onClick={changePassword}>Update password</Button>
                    </div>
                </Card>
                <Card title="Signed-in devices" className="lg:col-span-2" actions={<Button size="sm" variant="secondary" onClick={() => api.post('/me/sessions/revoke-others').then(loadSessions)}>Sign out other app sessions</Button>}>
                    {sessions.length === 0 ? <p className="text-sm text-ee-muted">No app sessions. This browser session is signed in.</p> : (
                        <ul className="divide-y divide-ee-border">
                            {sessions.map((s) => (
                                <li key={s.id} className="flex items-center gap-3 py-3 text-sm">
                                    {s.client === 'app' ? <Smartphone className="size-5 text-ee-cyan" aria-hidden /> : <Laptop className="size-5 text-ee-cyan" aria-hidden />}
                                    <span className="flex-1"><span className="block">{s.device_name}</span><span className="text-xs text-ee-muted">Signed in {formatDate(s.created_at)} · {s.ip_address}</span></span>
                                    {s.current ? <Badge tone="cyan">This device</Badge> : <Button size="sm" variant="ghost" onClick={() => api.delete(`/me/sessions/${s.id}`).then(loadSessions)}>Sign out</Button>}
                                </li>
                            ))}
                        </ul>
                    )}
                    <p className="mt-3 flex items-center gap-1.5 text-xs text-ee-muted"><ShieldCheck className="size-3.5" />Signing out a device revokes its access immediately.</p>
                </Card>
            </div>
        </PortalLayout>
    );
}
