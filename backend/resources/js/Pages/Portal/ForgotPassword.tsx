import { Link, router } from '@inertiajs/react';
import axios from 'axios';
import { KeyRound, Lock, Mail } from 'lucide-react';
import { useState } from 'react';
import AuthShell, { PasswordRules, passwordProblems } from '@/Components/AuthShell';
import { Alert, Button, Field, Input } from '@/Components/ui';
import { apiError } from '@/lib/api';

/** Uses the public password-reset API: a code goes to the email or mobile, then a new password is set. */
const publicApi = axios.create({ baseURL: '/api/v1', headers: { Accept: 'application/json' } });

export default function ForgotPassword() {
    const [identifier, setIdentifier] = useState('');
    const [sent, setSent] = useState(false);
    const [code, setCode] = useState('');
    const [password, setPassword] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [fields, setFields] = useState<Record<string, string>>({});

    const send = async () => {
        setBusy(true); setError(null); setFields({});
        try {
            await publicApi.post('/auth/password/forgot', { identifier: identifier.trim() });
            setSent(true);
        } catch (e) {
            const x = apiError(e); setError(x.message); setFields(x.fields);
        } finally { setBusy(false); }
    };
    const reset = async () => {
        setBusy(true); setError(null); setFields({});
        try {
            await publicApi.post('/auth/password/reset', { identifier: identifier.trim(), code: code.trim(), password });
            router.visit('/login?reset=1');
        } catch (e) {
            const x = apiError(e); setError(x.message); setFields(x.fields);
        } finally { setBusy(false); }
    };
    const byEmail = identifier.includes('@');

    return (
        <AuthShell title="Reset password" heading={sent ? 'Enter the code' : 'Reset your password'}
            subtitle={sent ? `If an account matches, we sent a code to your ${byEmail ? 'email' : 'mobile'}. Enter it with your new password.` : 'Enter the email or mobile number on your account. We will send you a code.'}
            footer={<Link href="/login" className="text-ee-cyan hover:underline">Back to sign in</Link>}>
            {error && <Alert tone="rose">{error}</Alert>}
            {!sent ? (
                <form onSubmit={(e) => { e.preventDefault(); send(); }} className="space-y-5">
                    <Field label="Email or mobile number" htmlFor="identifier" error={fields.identifier}>
                        <div className="relative">
                            <Mail className="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-ee-faint" aria-hidden />
                            <Input id="identifier" className="pl-9" autoComplete="username" autoCapitalize="none" value={identifier} onChange={(e) => setIdentifier(e.target.value)} autoFocus />
                        </div>
                    </Field>
                    <Button type="submit" size="lg" className="w-full" loading={busy} disabled={!identifier.trim()}>Send code</Button>
                </form>
            ) : (
                <form onSubmit={(e) => { e.preventDefault(); reset(); }} className="space-y-4">
                    <Field label="Code" htmlFor="code" error={fields.code}>
                        <div className="relative">
                            <KeyRound className="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-ee-faint" aria-hidden />
                            <Input id="code" className="pl-9 font-mono tracking-[0.3em]" inputMode="numeric" autoComplete="one-time-code" value={code} onChange={(e) => setCode(e.target.value.replace(/\D/g, ''))} autoFocus />
                        </div>
                    </Field>
                    <Field label="New password" htmlFor="password" error={fields.password}>
                        <div className="relative">
                            <Lock className="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-ee-faint" aria-hidden />
                            <Input id="password" className="pl-9" type="password" autoComplete="new-password" value={password} onChange={(e) => setPassword(e.target.value)} />
                        </div>
                    </Field>
                    <PasswordRules password={password} />
                    <Button type="submit" size="lg" className="w-full" loading={busy} disabled={!code || !passwordProblems(password).every((r) => r.ok)}>Set new password</Button>
                    <div className="flex flex-wrap justify-between gap-2 text-sm">
                        <button type="button" className="text-ee-cyan hover:underline" onClick={send} disabled={busy}>Send a new code</button>
                        <button type="button" className="text-ee-muted hover:text-ee-text" onClick={() => { setSent(false); setCode(''); setPassword(''); }}>Use a different email or mobile</button>
                    </div>
                </form>
            )}
        </AuthShell>
    );
}
