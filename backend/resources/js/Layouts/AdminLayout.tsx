import { Head, Link, router, usePage } from '@inertiajs/react';
import { Activity, BadgeCheck, Bell, Code2, CreditCard, LayoutDashboard, LogOut, Menu, MoreHorizontal, ScrollText, Settings, TrendingUp, Users, X } from 'lucide-react';
import { ReactNode, useEffect, useState } from 'react';
import { EagleMark } from '@/Components/Brand';
import Flash from '@/Components/Flash';
import { cx } from '@/Components/ui';
import { SharedProps } from '@/types';
import { humanize } from '@/lib/format';

type Item = { href: string; label: string; short?: string; icon: typeof Activity; perm: string; exact?: boolean; also?: string[]; badge?: 'approvals' | 'payments' };

const items: Item[] = [
    { href: '/admin', label: 'Dashboard', short: 'Home', icon: LayoutDashboard, perm: 'dashboard.view', exact: true },
    { href: '/admin/approvals', label: 'Approvals', icon: BadgeCheck, perm: 'applications.review', badge: 'approvals' },
    { href: '/admin/users', label: 'Users', icon: Users, perm: 'users.view' },
    { href: '/admin/activity', label: 'Check Activity', short: 'Activity', icon: Activity, perm: 'verification.view' },
    { href: '/admin/api-builder', label: 'API Builder', icon: Code2, perm: 'checks.manage', also: ['/admin/credentials'] },
    { href: '/admin/profit', label: 'Profit & Loss', icon: TrendingUp, perm: 'payments.manage' },
    { href: '/admin/payments', label: 'Payments', icon: CreditCard, perm: 'payments.manage', badge: 'payments' },
    { href: '/admin/notifications', label: 'Notifications', icon: Bell, perm: 'notifications.manage' },
    { href: '/admin/settings/payments', label: 'Settings', icon: Settings, perm: 'settings.manage', also: ['/admin/delivery', '/admin/settings', '/admin/team'] },
    { href: '/admin/audit', label: 'Audit Logs', icon: ScrollText, perm: 'audit.view' },
];

export default function AdminLayout({ title, children, actions }: { title: string; children: ReactNode; actions?: ReactNode }) {
    const { admin, app } = usePage<SharedProps>().props;
    const vEnv = app.verification_environment;
    const url = usePage().url.split('?')[0];
    const [open, setOpen] = useState(false);
    const visible = items.filter((i) => admin?.permissions.includes(i.perm));
    const isActive = (i: Item) => (i.exact ? url === i.href : [i.href, ...(i.also ?? [])].some((h) => url.startsWith(h)));
    const badge = (i: Item) => (i.badge ? admin?.badges?.[i.badge] ?? 0 : 0);
    const tabs = visible.slice(0, 4);
    const moreActive = visible.slice(4).some(isActive);

    // The open menu covers the page: stop the page behind it from scrolling, and close it on navigation.
    useEffect(() => {
        if (!open) return;
        const prev = document.body.style.overflow;
        document.body.style.overflow = 'hidden';
        const off = router.on('start', () => setOpen(false));
        const onKey = (e: KeyboardEvent) => e.key === 'Escape' && setOpen(false);
        window.addEventListener('keydown', onKey);
        return () => { document.body.style.overflow = prev; off(); window.removeEventListener('keydown', onKey); };
    }, [open]);

    const sidebar = (
        <nav className="flex h-full flex-col gap-1 overflow-y-auto p-3 pt-[max(0.75rem,env(safe-area-inset-top))]" aria-label="Admin">
            <div className="mb-4 flex items-center justify-between">
                <Link href="/admin" className="flex items-center gap-2 px-2 py-1">
                    <EagleMark className="size-7" />
                    <span className="font-display text-sm font-bold tracking-widest">EAGLE<span className="text-ee-cyan">EYE</span> <span className="font-normal text-ee-faint">ADMIN</span></span>
                </Link>
                <button className="rounded p-2 text-ee-muted lg:hidden" onClick={() => setOpen(false)} aria-label="Close menu"><X className="size-5" /></button>
            </div>
            {visible.map((i) => (
                <Link key={i.href} href={i.href} prefetch={['hover', 'click']} cacheFor="10s" aria-current={isActive(i) ? 'page' : undefined}
                    className={cx('flex items-center gap-2.5 rounded-ee px-2.5 py-2.5 text-sm lg:py-2', isActive(i) ? 'bg-ee-cyan/10 text-ee-cyan' : 'text-ee-muted hover:bg-ee-raised hover:text-ee-text')}>
                    <i.icon className="size-4" aria-hidden /><span className="flex-1">{i.label}</span>
                    {badge(i) > 0 && <span className="rounded-full bg-ee-amber/15 px-2 py-0.5 font-mono text-[11px] text-ee-amber">{badge(i)}</span>}
                </Link>
            ))}
            <div className="mt-auto border-t border-ee-border pt-3 pb-[env(safe-area-inset-bottom)] text-xs">
                <p className="truncate px-2.5 text-ee-text">{admin?.name}</p>
                <p className="px-2.5 text-ee-faint">{humanize(admin?.role)}</p>
                <button onClick={() => router.post('/admin/logout')} className="mt-2 flex w-full items-center gap-2 rounded-ee px-2.5 py-2 text-ee-muted hover:bg-ee-raised hover:text-ee-text"><LogOut className="size-4" />Sign out</button>
            </div>
        </nav>
    );

    return (
        <div className="min-h-dvh pb-[calc(4rem+env(safe-area-inset-bottom))] lg:grid lg:grid-cols-[232px_1fr] lg:pb-0">
            <Head title={title} />
            <aside className="sticky top-0 hidden h-screen border-r border-ee-border bg-ee-surface lg:block">{sidebar}</aside>

            {/* Phone/tablet menu: slides in from the left. */}
            <div className={cx('fixed inset-0 z-50 lg:hidden', open ? 'pointer-events-auto' : 'pointer-events-none')} aria-hidden={!open}>
                <div className={cx('absolute inset-0 bg-black/60 transition-opacity duration-200', open ? 'opacity-100' : 'opacity-0')} onClick={() => setOpen(false)} />
                <aside className={cx('absolute inset-y-0 left-0 w-72 max-w-[85vw] border-r border-ee-border bg-ee-surface transition-transform duration-200 ease-out', open ? 'translate-x-0' : '-translate-x-full')}>
                    {open && sidebar}
                </aside>
            </div>

            <div className="min-w-0">
                <header className="sticky top-0 z-30 box-content flex h-14 items-center gap-3 border-b border-ee-border bg-ee-bg px-4 pt-[env(safe-area-inset-top)] lg:px-6">
                    <button className="-ml-1 rounded p-1.5 text-ee-muted lg:hidden" onClick={() => setOpen(true)} aria-label="Open menu" aria-expanded={open}><Menu className="size-5" /></button>
                    <h1 className="min-w-0 truncate font-display text-lg font-semibold">{title}</h1>
                    {actions && <div className="ml-auto hidden items-center gap-2 sm:flex">{actions}</div>}
                </header>
                {vEnv && vEnv !== 'production' && <EnvNotice env={vEnv} />}
                <main className="p-4 lg:p-6">
                    {actions && <div className="-mt-1 mb-4 flex flex-wrap gap-2 sm:hidden">{actions}</div>}
                    <Flash />
                    {children}
                </main>
            </div>

            {/* Phone/tablet: the four most used sections, the rest under More. */}
            <nav className="fixed inset-x-0 bottom-0 z-40 grid border-t border-ee-border bg-ee-bg pb-[env(safe-area-inset-bottom)] lg:hidden" style={{ gridTemplateColumns: `repeat(${tabs.length + 1}, minmax(0, 1fr))` }} aria-label="Admin sections">
                {tabs.map((i) => (
                    <Link key={i.href} href={i.href} prefetch={['hover', 'click']} cacheFor="10s" aria-current={isActive(i) ? 'page' : undefined}
                        className={cx('relative flex min-h-14 flex-col items-center justify-center gap-0.5 text-[11px]', isActive(i) ? 'text-ee-cyan' : 'text-ee-muted')}>
                        <i.icon className="size-5" aria-hidden />{i.short ?? i.label}
                        {badge(i) > 0 && <span className="absolute top-1.5 left-1/2 ml-2 min-w-4 rounded-full bg-ee-amber px-1 text-center font-mono text-[10px] leading-4 text-ee-ink">{badge(i)}</span>}
                    </Link>
                ))}
                <button onClick={() => setOpen(true)} className={cx('flex min-h-14 flex-col items-center justify-center gap-0.5 text-[11px]', moreActive ? 'text-ee-cyan' : 'text-ee-muted')}>
                    <MoreHorizontal className="size-5" aria-hidden />More
                </button>
            </nav>
        </div>
    );
}

/** Reminder that checks don't call real providers. One line on phones; tap to read more. */
function EnvNotice({ env }: { env: string }) {
    const mock = env === 'mock';
    return (
        <details className={cx('group border-b px-4 py-2 text-sm lg:px-6', mock ? 'border-ee-amber/40 bg-ee-amber/10 text-ee-amber' : 'border-ee-cyan/30 bg-ee-cyan/5 text-ee-cyan')}>
            <summary className="cursor-pointer list-none [&::-webkit-details-marker]:hidden">
                {mock ? <><b>Mock mode</b>: checks return fake responses.</> : <><b>Test mode</b>: checks use each provider's test credentials.</>}
                <span className="ml-1 underline decoration-dotted group-open:hidden">Details</span>
            </summary>
            <p className="mt-1">
                {mock
                    ? <>No provider is called. Set <code className="font-mono">VERIFICATION_ENVIRONMENT=test</code> (or <code className="font-mono">production</code>) in the server's <code className="font-mono">.env</code> file to call real providers.</>
                    : <>Switch <code className="font-mono">VERIFICATION_ENVIRONMENT</code> to <code className="font-mono">production</code> in the server's <code className="font-mono">.env</code> file when you go live.</>}
            </p>
        </details>
    );
}
