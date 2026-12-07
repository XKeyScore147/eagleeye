import { Head, Link } from '@inertiajs/react';
import { Check, Circle } from 'lucide-react';
import { ReactNode } from 'react';
import { EagleMark, Wordmark } from '@/Components/Brand';
import { cx } from '@/Components/ui';

/** Centred layout for sign-in, sign-up and password reset (also the PWA's first screens). */
export default function AuthShell({ title, heading, subtitle, step, children, footer }: { title: string; heading: string; subtitle?: ReactNode; step?: string; children: ReactNode; footer?: ReactNode }) {
    return (
        <div className="ee-grid-bg ee-safe flex min-h-dvh items-center justify-center px-4 py-10">
            <Head title={title} />
            <div className="w-full max-w-md">
                <Link href="/" className="mb-8 flex flex-col items-center gap-4" aria-label="EagleEye">
                    <EagleMark className="size-16 drop-shadow-[0_0_24px_rgba(0,231,240,0.35)]" />
                    <Wordmark className="h-7" />
                </Link>
                <div className="ee-angle space-y-5 border border-ee-border bg-ee-surface p-6 sm:p-7">
                    <div>
                        {step && <p className="mb-1 font-mono text-xs uppercase tracking-wider text-ee-cyan">{step}</p>}
                        <h1 className="font-display text-xl font-semibold">{heading}</h1>
                        {subtitle && <p className="mt-1 text-sm text-ee-muted">{subtitle}</p>}
                    </div>
                    {children}
                </div>
                {footer && <div className="mt-6 text-center text-sm text-ee-muted">{footer}</div>}
            </div>
        </div>
    );
}

export function passwordProblems(pw: string) {
    return [
        { ok: pw.length >= 8, label: 'At least 8 characters' },
        { ok: /[A-Za-z]/.test(pw), label: 'A letter' },
        { ok: /\d/.test(pw), label: 'A number' },
    ];
}

export function PasswordRules({ password }: { password: string }) {
    return (
        <ul className="grid grid-cols-1 gap-1 text-xs sm:grid-cols-3" aria-label="Password rules">
            {passwordProblems(password).map((r) => (
                <li key={r.label} className={cx('flex items-center gap-1.5', r.ok ? 'text-ee-green' : 'text-ee-muted')}>
                    {r.ok ? <Check className="size-3.5" aria-hidden /> : <Circle className="size-3" aria-hidden />}{r.label}
                    <span className="sr-only">{r.ok ? '(done)' : '(not yet)'}</span>
                </li>
            ))}
        </ul>
    );
}
