import { Head, useForm } from '@inertiajs/react';
import { EagleMark } from '@/Components/Brand';
import { Button, Field, Input } from '@/Components/ui';

export default function Login() {
    const form = useForm({ email: '', password: '' });
    return (
        <div className="ee-grid-bg flex min-h-screen items-center justify-center px-4">
            <Head title="Staff sign in" />
            <form onSubmit={(e) => { e.preventDefault(); form.post('/admin/login'); }} className="ee-angle w-full max-w-sm space-y-5 border border-ee-border bg-ee-surface p-7">
                <div className="flex items-center gap-3">
                    <EagleMark className="size-10" />
                    <div><p className="font-display font-bold tracking-widest">EAGLE<span className="text-ee-cyan">EYE</span></p><p className="text-xs text-ee-faint">Staff console</p></div>
                </div>
                <Field label="Work email" htmlFor="email" error={form.errors.email}><Input id="email" type="email" autoComplete="username" value={form.data.email} onChange={(e) => form.setData('email', e.target.value)} autoFocus /></Field>
                <Field label="Password" htmlFor="password" error={form.errors.password}><Input id="password" type="password" autoComplete="current-password" value={form.data.password} onChange={(e) => form.setData('password', e.target.value)} /></Field>
                <Button type="submit" className="w-full" loading={form.processing}>Continue</Button>
                <p className="text-xs text-ee-faint">Multi-factor authentication is required for every staff sign-in.</p>
            </form>
        </div>
    );
}
