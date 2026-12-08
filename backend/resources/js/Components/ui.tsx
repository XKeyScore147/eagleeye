import { Link } from '@inertiajs/react';
import { AlertTriangle, Check, ChevronDown, SlidersHorizontal, CheckCircle2, Clock, Copy, Loader2, MinusCircle, X, XCircle } from 'lucide-react';
import { ButtonHTMLAttributes, Children, InputHTMLAttributes, ReactElement, ReactNode, cloneElement, isValidElement, SelectHTMLAttributes, TextareaHTMLAttributes, forwardRef, useEffect, useId, useState } from 'react';

export function cx(...c: (string | false | null | undefined)[]) {
    return c.filter(Boolean).join(' ');
}

type Variant = 'primary' | 'secondary' | 'ghost' | 'danger';
const variants: Record<Variant, string> = {
    primary: 'bg-ee-cyan text-ee-ink hover:bg-[#3df0f6] font-semibold',
    secondary: 'border border-ee-border-strong bg-ee-raised text-ee-text hover:border-ee-cyan/60',
    ghost: 'text-ee-muted hover:text-ee-text hover:bg-ee-raised',
    danger: 'border border-ee-rose/50 text-ee-rose hover:bg-ee-rose/10',
};

export const Button = forwardRef<HTMLButtonElement, ButtonHTMLAttributes<HTMLButtonElement> & { variant?: Variant; loading?: boolean; size?: 'sm' | 'md' | 'lg' }>(
    ({ variant = 'primary', loading, size = 'md', className, children, disabled, ...rest }, ref) => (
        <button
            ref={ref}
            disabled={disabled || loading}
            className={cx(
                'inline-flex shrink-0 items-center justify-center gap-2 whitespace-nowrap rounded-ee transition-colors disabled:cursor-not-allowed disabled:opacity-50',
                size === 'sm' && 'h-8 px-3 text-sm',
                size === 'md' && 'h-10 px-4 text-sm',
                size === 'lg' && 'h-12 px-5 text-base',
                variants[variant],
                className,
            )}
            {...rest}
        >
            {loading && <Loader2 className="size-4 animate-spin" aria-hidden />}
            {children}
        </button>
    ),
);

export function LinkButton({ href, variant = 'primary', className, children }: { href: string; variant?: Variant; className?: string; children: ReactNode }) {
    return (
        <Link href={href} className={cx('inline-flex h-10 items-center justify-center gap-2 rounded-ee px-4 text-sm transition-colors', variants[variant], className)}>
            {children}
        </Link>
    );
}

export function Field({ label, error, hint, children, htmlFor, required }: { label: ReactNode; error?: string; hint?: ReactNode; children: ReactNode; htmlFor?: string; required?: boolean }) {
    return (
        <div className="space-y-1.5">
            <label htmlFor={htmlFor} className="block text-sm font-medium text-ee-text">
                {label}
                {required && <span className="ml-0.5 text-ee-cyan" aria-hidden>*</span>}
            </label>
            {children}
            {hint && !error && <p className="text-xs text-ee-faint">{hint}</p>}
            {error && (
                <p className="flex items-start gap-1.5 text-xs text-ee-rose" role="alert">
                    <AlertTriangle className="mt-px size-3.5 shrink-0" aria-hidden />
                    {error}
                </p>
            )}
        </div>
    );
}

const inputBase = 'w-full rounded-ee border bg-ee-bg px-3 text-base sm:text-sm text-ee-text placeholder:text-ee-faint focus:border-ee-cyan focus:outline-none focus:ring-1 focus:ring-ee-cyan disabled:opacity-60';

export const Input = forwardRef<HTMLInputElement, InputHTMLAttributes<HTMLInputElement> & { invalid?: boolean }>(({ invalid, className, ...rest }, ref) => (
    <input ref={ref} aria-invalid={invalid || undefined} className={cx(inputBase, 'h-10', invalid ? 'border-ee-rose' : 'border-ee-border-strong', className)} {...rest} />
));

export function Select({ invalid, className, children, ...rest }: SelectHTMLAttributes<HTMLSelectElement> & { invalid?: boolean }) {
    return (
        <select aria-invalid={invalid || undefined} className={cx(inputBase, 'h-10', invalid ? 'border-ee-rose' : 'border-ee-border-strong', className)} {...rest}>
            {children}
        </select>
    );
}

export function Textarea({ invalid, className, ...rest }: TextareaHTMLAttributes<HTMLTextAreaElement> & { invalid?: boolean }) {
    return <textarea aria-invalid={invalid || undefined} className={cx(inputBase, 'py-2', invalid ? 'border-ee-rose' : 'border-ee-border-strong', className)} {...rest} />;
}

export function Checkbox({ label, checked, onChange, id }: { label: ReactNode; checked: boolean; onChange: (v: boolean) => void; id?: string }) {
    const auto = useId();
    return (
        <label htmlFor={id ?? auto} className="flex cursor-pointer items-start gap-3 text-sm text-ee-muted">
            <input id={id ?? auto} type="checkbox" checked={checked} onChange={(e) => onChange(e.target.checked)} className="mt-0.5 size-4 shrink-0 accent-[#00E7F0]" />
            <span>{label}</span>
        </label>
    );
}

export function Card({ children, className, title, actions, angular }: { children: ReactNode; className?: string; title?: ReactNode; actions?: ReactNode; angular?: boolean }) {
    return (
        <section className={cx('border border-ee-border bg-ee-surface', angular ? 'ee-angle' : 'rounded-ee', className)}>
            {(title || actions) && (
                <header className="flex items-center justify-between gap-3 border-b border-ee-border px-5 py-3">
                    <h2 className="font-display text-sm font-semibold tracking-wide text-ee-text">{title}</h2>
                    {actions}
                </header>
            )}
            <div className="p-5">{children}</div>
        </section>
    );
}

export type Tone = 'green' | 'amber' | 'rose' | 'cyan' | 'neutral';
const toneClass: Record<Tone, string> = {
    green: 'border-ee-green/40 bg-ee-green/10 text-ee-green',
    amber: 'border-ee-amber/40 bg-ee-amber/10 text-ee-amber',
    rose: 'border-ee-rose/40 bg-ee-rose/10 text-ee-rose',
    cyan: 'border-ee-cyan/40 bg-ee-cyan/10 text-ee-cyan',
    neutral: 'border-ee-border-strong bg-ee-raised text-ee-muted',
};
const toneIcon: Record<Tone, typeof Check> = { green: CheckCircle2, amber: Clock, rose: XCircle, cyan: CheckCircle2, neutral: MinusCircle };

/** Every status pairs color with an icon and a text label. */
export function Badge({ tone = 'neutral', children, icon = true }: { tone?: Tone; children: ReactNode; icon?: boolean }) {
    const Icon = toneIcon[tone];
    return (
        <span className={cx('inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-xs font-medium whitespace-nowrap', toneClass[tone])}>
            {icon && <Icon className="size-3.5" aria-hidden />}
            {children}
        </span>
    );
}

export function statusTone(status?: string | null): Tone {
    switch (status) {
        case 'verified': case 'approved': case 'paid': case 'credited': case 'settled': case 'processed': case 'sent': case 'published': case 'resolved':
            return 'green';
        case 'pending': case 'pending_approval': case 'processing': case 'created': case 'more_info_required': case 'incomplete': case 'active': case 'draft': case 'open': case 'received':
            return 'amber';
        case 'failed': case 'rejected': case 'suspended': case 'expired': case 'no_match': case 'released': case 'skipped':
            return status === 'no_match' ? 'neutral' : 'rose';
        default:
            return 'neutral';
    }
}

export function OutcomeBadge({ outcome, label }: { outcome: string | null; label?: string }) {
    const map: Record<string, [Tone, string]> = { verified: ['green', 'Found'], no_match: ['neutral', 'Not found'], failed: ['rose', 'Failed'] };
    const [tone, text]: [Tone, string] = outcome ? map[outcome] ?? ['neutral', outcome] : ['amber', 'In progress'];
    return <Badge tone={tone}>{label ?? text}</Badge>;
}

/** Clipboard API needs HTTPS; fall back to a hidden textarea on plain HTTP (e.g. testing over a LAN IP). */
export async function copyText(value: string): Promise<boolean> {
    try {
        if (navigator.clipboard && window.isSecureContext) { await navigator.clipboard.writeText(value); return true; }
    } catch { /* fall through */ }
    const t = document.createElement('textarea');
    t.value = value; t.setAttribute('readonly', ''); t.style.position = 'fixed'; t.style.opacity = '0';
    document.body.appendChild(t); t.select(); t.setSelectionRange(0, value.length);
    let ok = false;
    try { ok = document.execCommand('copy'); } catch { ok = false; }
    t.remove();
    return ok;
}

export function CopyButton({ value, label = 'Copy' }: { value: string; label?: string }) {
    const [done, setDone] = useState(false);
    return (
        <button
            type="button"
            onClick={() => copyText(value).then((ok) => { if (ok) { setDone(true); setTimeout(() => setDone(false), 1500); } })}
            className="inline-flex items-center gap-1 rounded px-1.5 py-0.5 text-xs text-ee-muted hover:bg-ee-raised hover:text-ee-cyan"
            aria-label={`${label} ${value}`}
        >
            {done ? <Check className="size-3.5 text-ee-green" aria-hidden /> : <Copy className="size-3.5" aria-hidden />}
            {done ? 'Copied' : label}
        </button>
    );
}

export function Mono({ children, className }: { children: ReactNode; className?: string }) {
    return <span className={cx('font-mono text-[0.85em] tracking-tight', className)}>{children}</span>;
}

export function Modal({ open, onClose, title, children, footer, wide }: { open: boolean; onClose: () => void; title: ReactNode; children: ReactNode; footer?: ReactNode; wide?: boolean }) {
    useEffect(() => {
        if (!open) return;
        const onKey = (e: KeyboardEvent) => e.key === 'Escape' && onClose();
        window.addEventListener('keydown', onKey);
        const overflow = document.body.style.overflow;
        document.body.style.overflow = 'hidden'; // the page behind must not scroll
        return () => { window.removeEventListener('keydown', onKey); document.body.style.overflow = overflow; };
    }, [open, onClose]);
    if (!open) return null;
    return (
        <div className="fixed inset-0 z-50 flex items-end justify-center bg-black/70 p-0 sm:items-center sm:p-6" role="dialog" aria-modal="true" onMouseDown={(e) => e.target === e.currentTarget && onClose()}>
            <div className={cx('ee-arrive w-full border border-ee-border-strong bg-ee-surface shadow-2xl sm:rounded-ee', wide ? 'max-w-3xl' : 'max-w-lg')}>
                <div className="flex items-center justify-between border-b border-ee-border px-5 py-3">
                    <h2 className="font-display font-semibold">{title}</h2>
                    <button onClick={onClose} className="rounded p-1 text-ee-muted hover:bg-ee-raised hover:text-ee-text" aria-label="Close">
                        <X className="size-5" />
                    </button>
                </div>
                <div className="max-h-[70dvh] overflow-y-auto overscroll-contain p-5">{children}</div>
                {footer && <div className="flex justify-end gap-2 border-t border-ee-border px-5 py-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] sm:pb-3">{footer}</div>}
            </div>
        </div>
    );
}

export function Alert({ tone = 'cyan', title, children }: { tone?: Tone; title?: ReactNode; children?: ReactNode }) {
    const Icon = tone === 'rose' ? XCircle : tone === 'amber' ? AlertTriangle : tone === 'green' ? CheckCircle2 : AlertTriangle;
    return (
        <div className={cx('flex gap-3 rounded-ee border px-4 py-3 text-sm', toneClass[tone])} role={tone === 'rose' ? 'alert' : 'status'}>
            <Icon className="mt-0.5 size-4 shrink-0" aria-hidden />
            <div className="space-y-1">
                {title && <p className="font-semibold">{title}</p>}
                {children && <div className="text-ee-text/90">{children}</div>}
            </div>
        </div>
    );
}

export function EmptyState({ icon: Icon, title, children }: { icon: typeof Check; title: string; children?: ReactNode }) {
    return (
        <div className="flex flex-col items-center gap-2 px-6 py-12 text-center">
            <Icon className="size-8 text-ee-faint" aria-hidden />
            <p className="font-display font-semibold">{title}</p>
            {children && <div className="max-w-sm text-sm text-ee-muted">{children}</div>}
        </div>
    );
}

export function Pagination({ links }: { links: { url: string | null; label: string; active: boolean }[] }) {
    if (!links || links.length <= 3) return null;
    return (
        <nav className="flex flex-wrap gap-1 pt-4" aria-label="Pagination">
            {links.map((l, i) => (
                <Link
                    key={i}
                    href={l.url ?? '#'}
                    preserveScroll
                    className={cx('min-w-8 rounded px-2.5 py-1 text-center text-sm', l.active ? 'bg-ee-cyan text-ee-ink' : 'text-ee-muted hover:bg-ee-raised', !l.url && 'pointer-events-none opacity-40')}
                    dangerouslySetInnerHTML={{ __html: l.label }}
                />
            ))}
        </nav>
    );
}

export function Tabs<T extends string>({ value, onChange, tabs }: { value: T; onChange: (v: T) => void; tabs: { value: T; label: ReactNode }[] }) {
    return (
        <div className="flex gap-1 overflow-x-auto border-b border-ee-border" role="tablist">
            {tabs.map((t) => (
                <button
                    key={t.value}
                    role="tab"
                    aria-selected={value === t.value}
                    onClick={() => onChange(t.value)}
                    className={cx('-mb-px border-b-2 px-3 py-2 text-sm whitespace-nowrap', value === t.value ? 'border-ee-cyan text-ee-text' : 'border-transparent text-ee-muted hover:text-ee-text')}
                >
                    {t.label}
                </button>
            ))}
        </div>
    );
}

export function Stat({ label, value, hint, tone }: { label: string; value: ReactNode; hint?: ReactNode; tone?: Tone }) {
    return (
        <div className="rounded-ee border border-ee-border bg-ee-surface p-4">
            <p className="text-xs uppercase tracking-wider text-ee-faint">{label}</p>
            <p className={cx('mt-1 font-display text-2xl font-semibold', tone === 'rose' && 'text-ee-rose', tone === 'amber' && 'text-ee-amber', tone === 'green' && 'text-ee-green')}>{value}</p>
            {hint && <p className="mt-1 text-xs text-ee-muted">{hint}</p>}
        </div>
    );
}

export function Table({ head, children, empty, stack = true }: { head: ReactNode[]; children: ReactNode; empty?: ReactNode; stack?: boolean }) {
    // On phones each row becomes a card: the first cell is its title, the others are "label: value" lines.
    const rows = Children.map(children, (row) => {
        if (!stack || !isValidElement<{ children?: ReactNode }>(row) || row.type !== 'tr') return row;
        let i = 0;
        const cells = Children.map(row.props.children, (cell) => {
            if (!isValidElement(cell)) return cell;
            const label = head[i++];
            const text = typeof label === 'string' ? label : undefined;
            return cell.type === 'td' ? cloneElement(cell as ReactElement<Record<string, unknown>>, { 'data-label': text }) : cloneElement(cell as ReactElement<{ label?: string }>, { label: text });
        });
        return cloneElement(row, {}, cells);
    });
    return (
        <div className={cx('overflow-x-auto', stack && 'ee-stack')}>
            <table className="w-full text-left text-sm">
                <thead>
                    <tr className="border-b border-ee-border text-xs uppercase tracking-wider text-ee-faint">
                        {head.map((h, i) => (
                            <th key={i} className="px-3 py-2 font-medium whitespace-nowrap">{h}</th>
                        ))}
                    </tr>
                </thead>
                <tbody className="divide-y divide-ee-border/70">{rows}</tbody>
            </table>
            {empty}
        </div>
    );
}

export function Td({ children, className, mono, label }: { children?: ReactNode; className?: string; mono?: boolean; label?: string }) {
    return <td data-label={label || undefined} className={cx('px-3 py-2.5 align-top', mono && 'font-mono text-xs', className)}>{children}</td>;
}

/** Filter area for list pages: always visible on larger screens; behind a "Filters" button on phones. */
export function FilterPanel({ active, children }: { active: number; children: ReactNode }) {
    const [open, setOpen] = useState(false);
    return (
        <div className="mb-4">
            <button type="button" onClick={() => setOpen(!open)} aria-expanded={open}
                className="flex w-full items-center gap-2 rounded-ee border border-ee-border-strong bg-ee-bg px-3 py-2.5 text-sm md:hidden">
                <SlidersHorizontal className="size-4 text-ee-cyan" aria-hidden />Filters
                {active > 0 && <span className="rounded-full bg-ee-cyan/15 px-2 font-mono text-xs text-ee-cyan">{active}</span>}
                <ChevronDown className={cx('ml-auto size-4 transition-transform', open && 'rotate-180')} aria-hidden />
            </button>
            <div className={cx('mt-3 md:mt-0 md:block', open ? 'block' : 'hidden')}>{children}</div>
        </div>
    );
}
