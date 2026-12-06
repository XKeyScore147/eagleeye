import { Head, router, useForm } from '@inertiajs/react';
import { ShieldCheck } from 'lucide-react';
import { Button, Field, Input } from '@/Components/ui';

export default function MfaChallenge() {
    const form = useForm({ code: '' });
    return (
        <div className="flex min-h-screen items-center justify-center px-4">
            <Head title="Verify sign-in" />
            <form onSubmit={(e) => { e.preventDefault(); form.post('/admin/mfa'); }} className="w-full max-w-sm space-y-5 rounded-ee border border-ee-border bg-ee-surface p-7">
                <ShieldCheck className="size-8 text-ee-cyan" aria-hidden />
                <h1 className="font-display text-xl font-semibold">Enter your authentication code</h1>
                <Field label="6-digit code" htmlFor="code" error={form.errors.code}><Input id="code" inputMode="numeric" autoComplete="one-time-code" maxLength={6} autoFocus value={form.data.code} onChange={(e) => form.setData('code', e.target.value)} className="text-center font-mono text-lg tracking-[0.4em]" /></Field>
                <Button type="submit" className="w-full" loading={form.processing}>Verify</Button>
                <button type="button" onClick={() => router.post('/admin/logout')} className="w-full text-center text-xs text-ee-muted hover:text-ee-text">Use a different account</button>
            </form>
        </div>
    );
}
