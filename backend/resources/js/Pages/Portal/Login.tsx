import { Link, useForm } from '@inertiajs/react';
import { Lock, Mail } from 'lucide-react';
import AuthShell from '@/Components/AuthShell';
import InstallPrompt from '@/Components/InstallPrompt';
import { Alert, Button, Checkbox, Field, Input } from '@/Components/ui';

export default function Login() {
    const form = useForm({ identifier: '', password: '', remember: true });
    const reset = typeof window !== 'undefined' && new URLSearchParams(window.location.search).has('reset');
    return (
        <AuthShell title="Sign in" heading="Welcome back" subtitle="Sign in to run checks, recharge your wallet and see results."
            footer={<>New to EagleEye? <Link href="/register" className="font-medium text-ee-cyan hover:underline">Create an account</Link></>}>
            {reset && <Alert tone="green">Password updated. Sign in with your new password.</Alert>}
            <form onSubmit={(e) => { e.preventDefault(); form.post('/login'); }} className="space-y-5">
                <Field label="Email or mobile number" htmlFor="identifier" error={form.errors.identifier}>
                    <div className="relative">
                        <Mail className="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-ee-faint" aria-hidden />
                        <Input id="identifier" className="pl-9" autoComplete="username" inputMode="email" autoCapitalize="none" value={form.data.identifier} onChange={(e) => form.setData('identifier', e.target.value)} invalid={!!form.errors.identifier} autoFocus />
                    </div>
                </Field>
                <Field label="Password" htmlFor="password" error={form.errors.password}>
                    <div className="relative">
                        <Lock className="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-ee-faint" aria-hidden />
                        <Input id="password" className="pl-9" type="password" autoComplete="current-password" value={form.data.password} onChange={(e) => form.setData('password', e.target.value)} />
                    </div>
                </Field>
                <div className="flex items-center justify-between gap-3">
                    <Checkbox label="Keep me signed in" checked={form.data.remember} onChange={(v) => form.setData('remember', v)} />
                    <Link href="/forgot-password" className="shrink-0 text-sm text-ee-cyan hover:underline">Forgot password?</Link>
                </div>
                <Button type="submit" size="lg" className="w-full" loading={form.processing}>Sign in</Button>
            </form>
            <InstallPrompt compact />
        </AuthShell>
    );
}
