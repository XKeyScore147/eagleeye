import { Head, useForm } from '@inertiajs/react';
import QRCode from 'qrcode';
import { useEffect, useState } from 'react';
import { Button, Field, Input, Mono } from '@/Components/ui';

export default function MfaSetup({ secret, otpauth_uri }: { secret: string; otpauth_uri: string }) {
    const form = useForm({ code: '' });
    const [qr, setQr] = useState('');
    useEffect(() => { QRCode.toDataURL(otpauth_uri, { margin: 1, width: 200, color: { dark: '#050A14', light: '#E6F1FF' } }).then(setQr); }, [otpauth_uri]);
    return (
        <div className="flex min-h-screen items-center justify-center px-4">
            <Head title="Set up MFA" />
            <form onSubmit={(e) => { e.preventDefault(); form.post('/admin/mfa/setup'); }} className="w-full max-w-md space-y-5 rounded-ee border border-ee-border bg-ee-surface p-7">
                <h1 className="font-display text-xl font-semibold">Set up two-factor authentication</h1>
                <ol className="list-decimal space-y-2 pl-5 text-sm text-ee-muted">
                    <li>Scan this code with an authenticator app (Google Authenticator, 1Password, Authy…).</li>
                    <li>Enter the 6-digit code it shows.</li>
                </ol>
                {qr && <img src={qr} alt="MFA QR code" className="mx-auto rounded" width={200} height={200} />}
                <p className="text-center text-xs text-ee-muted">Can't scan? Enter this key: <Mono className="break-all text-ee-cyan">{secret}</Mono></p>
                <Field label="6-digit code" htmlFor="code" error={form.errors.code}><Input id="code" inputMode="numeric" autoComplete="one-time-code" maxLength={6} value={form.data.code} onChange={(e) => form.setData('code', e.target.value)} className="text-center font-mono text-lg tracking-[0.4em]" /></Field>
                <Button type="submit" className="w-full" loading={form.processing}>Verify and continue</Button>
            </form>
        </div>
    );
}
