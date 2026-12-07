import { Link, useForm } from '@inertiajs/react';
import { Lock, Mail, Phone, User } from 'lucide-react';
import AuthShell, { PasswordRules, passwordProblems } from '@/Components/AuthShell';
import { Alert, Button, Checkbox, Field, Input } from '@/Components/ui';

type Props = { open: boolean; closed_message: string; policies: { terms_version: string; privacy_version: string } };

export default function Register({ open, closed_message, policies }: Props) {
    const form = useForm({ name: '', email: '', mobile: '', password: '', accept_terms: false, terms_version: policies.terms_version, privacy_version: policies.privacy_version });
    const e = form.errors as Record<string, string | undefined>;
    const pwOk = passwordProblems(form.data.password).every((r) => r.ok);
    const icon = (I: typeof Mail) => <I className="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-ee-faint" aria-hidden />;

    return (
        <AuthShell title="Create account" step="Step 1 of 4" heading="Create your account" subtitle="EagleEye is for approved customers. After this step you verify your email and mobile and add an ID proof; our team then reviews your account."
            footer={<>Already have an account? <Link href="/login" className="font-medium text-ee-cyan hover:underline">Sign in</Link></>}>
            {!open ? (
                <Alert tone="amber" title="Sign-ups are paused">{closed_message || 'New accounts are not being accepted right now. Please check back later.'}</Alert>
            ) : (
                <form onSubmit={(ev) => { ev.preventDefault(); form.post('/register'); }} className="space-y-4">
                    <Field label="Full name" htmlFor="name" error={e.name}>
                        <div className="relative">{icon(User)}<Input id="name" className="pl-9" autoComplete="name" value={form.data.name} onChange={(ev) => form.setData('name', ev.target.value)} invalid={!!e.name} autoFocus /></div>
                    </Field>
                    <Field label="Email" htmlFor="email" error={e.email}>
                        <div className="relative">{icon(Mail)}<Input id="email" className="pl-9" type="email" autoComplete="email" autoCapitalize="none" value={form.data.email} onChange={(ev) => form.setData('email', ev.target.value)} invalid={!!e.email} /></div>
                    </Field>
                    <Field label="Mobile number" htmlFor="mobile" error={e.mobile} hint="With country code if outside India, e.g. +91 98765 43210">
                        <div className="relative">{icon(Phone)}<Input id="mobile" className="pl-9" type="tel" inputMode="tel" autoComplete="tel" value={form.data.mobile} onChange={(ev) => form.setData('mobile', ev.target.value)} invalid={!!e.mobile} /></div>
                    </Field>
                    <Field label="Password" htmlFor="password" error={e.password}>
                        <div className="relative">{icon(Lock)}<Input id="password" className="pl-9" type="password" autoComplete="new-password" value={form.data.password} onChange={(ev) => form.setData('password', ev.target.value)} invalid={!!e.password} /></div>
                    </Field>
                    <PasswordRules password={form.data.password} />
                    <div>
                        <Checkbox label={<>I accept the <a href="/legal/terms" target="_blank" className="text-ee-cyan hover:underline">Terms</a> and <a href="/legal/privacy" target="_blank" className="text-ee-cyan hover:underline">Privacy Policy</a></>} checked={form.data.accept_terms} onChange={(v) => form.setData('accept_terms', v)} />
                        {(e.accept_terms || e.terms_version || e.privacy_version) && <p className="mt-1 text-xs text-ee-rose">{e.accept_terms ? 'Accept the terms to continue.' : e.terms_version ?? e.privacy_version}</p>}
                    </div>
                    <Button type="submit" size="lg" className="w-full" loading={form.processing} disabled={!pwOk || !form.data.accept_terms}>Create account</Button>
                </form>
            )}
        </AuthShell>
    );
}
