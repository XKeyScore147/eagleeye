import { Head, useForm } from '@inertiajs/react';
import { Smartphone } from 'lucide-react';
import { EagleMark, Wordmark } from '@/Components/Brand';
import { Button, Checkbox, Field, Input } from '@/Components/ui';

export default function Login() {
    const form = useForm({ identifier: '', password: '', remember: false });
    return (
        <div className="ee-grid-bg flex min-h-screen items-center justify-center px-4 py-10">
            <Head title="Sign in" />
            <div className="w-full max-w-md">
                <div className="mb-8 flex flex-col items-center gap-4">
                    <EagleMark className="size-16 drop-shadow-[0_0_24px_rgba(0,231,240,0.35)]" />
                    <Wordmark className="h-7" />
                </div>
                <form onSubmit={(e) => { e.preventDefault(); form.post('/login'); }} className="ee-angle space-y-5 border border-ee-border bg-ee-surface p-7">
                    <div>
                        <h1 className="font-display text-xl font-semibold">Sign in to your account</h1>
                        <p className="mt-1 text-sm text-ee-muted">Run checks, recharge your wallet and view results.</p>
                    </div>
                    <Field label="Email or mobile number" htmlFor="identifier" error={form.errors.identifier}>
                        <Input id="identifier" autoComplete="username" value={form.data.identifier} onChange={(e) => form.setData('identifier', e.target.value)} invalid={!!form.errors.identifier} autoFocus />
                    </Field>
                    <Field label="Password" htmlFor="password" error={form.errors.password}>
                        <Input id="password" type="password" autoComplete="current-password" value={form.data.password} onChange={(e) => form.setData('password', e.target.value)} />
                    </Field>
                    <Checkbox label="Keep me signed in on this device" checked={form.data.remember} onChange={(v) => form.setData('remember', v)} />
                    <Button type="submit" size="lg" className="w-full" loading={form.processing}>Sign in</Button>
                </form>
                <div className="mt-6 flex items-start gap-3 rounded-ee border border-ee-border bg-ee-surface/60 p-4 text-sm text-ee-muted">
                    <Smartphone className="mt-0.5 size-5 shrink-0 text-ee-cyan" aria-hidden />
                    <p><span className="font-medium text-ee-text">New to EagleEye?</span> Create your account in the EagleEye app for iPhone or Android. Signup includes ID submission and verification of your email and mobile number.</p>
                </div>
            </div>
        </div>
    );
}
