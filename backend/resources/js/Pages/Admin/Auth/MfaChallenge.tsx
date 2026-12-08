import { Head, router, useForm } from '@inertiajs/react';
import { Mail, MessageCircle, ShieldCheck } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { Alert, Button, Field, Input } from '@/Components/ui';
import { adminApi, apiError } from '@/lib/api';

type Channel = 'authenticator' | 'email' | 'whatsapp';

export default function MfaChallenge({ channel = 'authenticator' }: { mode?: string; channel?: Channel }) {
    const form = useForm({ code: '' });
    const [sentTo, setSentTo] = useState<string | null>(null);
    const [sending, setSending] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [wait, setWait] = useState(0);
    const started = useRef(false);
    const usesCode = channel !== 'authenticator';

    const send = async () => {
        setSending(true);
        setError(null);
        try {
            const { data } = await adminApi.post('/admin/mfa/send');
            setSentTo(data.data.destination);
            setWait(data.data.resend_after_seconds ?? 45);
        } catch (e) {
            const err = apiError(e);
            setError(err.message);
            if (err.details?.retry_after_seconds) setWait(err.details.retry_after_seconds);
        } finally {
            setSending(false);
        }
    };

    useEffect(() => {
        if (usesCode && !started.current) { started.current = true; send(); }
    }, [usesCode]);
    useEffect(() => {
        if (wait <= 0) return;
        const t = setTimeout(() => setWait((w) => w - 1), 1000);
        return () => clearTimeout(t);
    }, [wait]);

    const Icon = channel === 'email' ? Mail : channel === 'whatsapp' ? MessageCircle : ShieldCheck;
    const title = channel === 'authenticator' ? 'Enter your authentication code' : channel === 'email' ? 'Check your email' : 'Check WhatsApp';

    return (
        <div className="flex min-h-screen items-center justify-center px-4">
            <Head title="Verify sign-in" />
            <form onSubmit={(e) => { e.preventDefault(); form.post('/admin/mfa'); }} className="w-full max-w-sm space-y-5 rounded-ee border border-ee-border bg-ee-surface p-7">
                <Icon className="size-8 text-ee-cyan" aria-hidden />
                <div>
                    <h1 className="font-display text-xl font-semibold">{title}</h1>
                    {usesCode && (
                        <p className="mt-1 text-sm text-ee-muted">
                            {sending && !sentTo ? 'Sending your sign-in code…' : sentTo ? <>We sent a 6-digit code to <span className="font-mono text-ee-text">{sentTo}</span>. It expires in 10 minutes.</> : 'Request a code to continue.'}
                        </p>
                    )}
                </div>
                {error && <Alert tone="rose">{error}</Alert>}
                <Field label="6-digit code" htmlFor="code" error={form.errors.code}>
                    <Input id="code" inputMode="numeric" autoComplete="one-time-code" maxLength={6} autoFocus value={form.data.code} onChange={(e) => form.setData('code', e.target.value)} className="text-center font-mono text-lg tracking-[0.4em]" />
                </Field>
                <Button type="submit" className="w-full" loading={form.processing}>Verify</Button>
                {usesCode && (
                    <button type="button" disabled={sending || wait > 0} onClick={send} className="w-full text-center text-sm text-ee-cyan hover:underline disabled:text-ee-faint disabled:no-underline">
                        {wait > 0 ? `Resend code in ${wait}s` : sending ? 'Sending…' : 'Resend code'}
                    </button>
                )}
                <button type="button" onClick={() => router.post('/admin/logout')} className="w-full text-center text-xs text-ee-muted hover:text-ee-text">Use a different account</button>
            </form>
        </div>
    );
}
