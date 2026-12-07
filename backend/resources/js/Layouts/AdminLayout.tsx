import { Head, Link, router, usePage } from '@inertiajs/react';
import { Activity, BadgeCheck, Settings, TrendingUp, Bell, Code2, CreditCard, LayoutDashboard, LogOut, Menu, ScrollText, Users, X } from 'lucide-react';
import { ReactNode, useState } from 'react';
import { EagleMark } from '@/Components/Brand';
import Flash from '@/Components/Flash';
import { cx } from '@/Components/ui';
import { SharedProps } from '@/types';
import { humanize } from '@/lib/format';

const items = [
    { href: '/admin', label: 'Dashboard', icon: LayoutDashboard, perm: 'dashboard.view', exact: true },
    { href: '/admin/approvals', label: 'Approvals', icon: BadgeCheck, perm: 'applications.review' },
    { href: '/admin/users', label: 'Users', icon: Users, perm: 'users.view' },
    { href: '/admin/api-builder', label: 'API Builder', icon: Code2, perm: 'checks.manage' },
    { href: '/admin/activity', label: 'Check Activity', icon: Activity, perm: 'verification.view' },
    { href: '/admin/profit', label: 'Profit & Loss', icon: TrendingUp, perm: 'payments.manage' },
    { href: '/admin/payments', label: 'Payments', icon: CreditCard, perm: 'payments.manage' },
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

    const sidebar = (
        <nav className="flex h-full flex-col gap-1 p-3" aria-label="Admin">
            <Link href="/admin" className="mb-4 flex items-center gap-2 px-2 py-1">
                <EagleMark className="size-7" />
                <span className="font-display text-sm font-bold tracking-widest">EAGLE<span className="text-ee-cyan">EYE</span> <span className="font-normal text-ee-faint">ADMIN</span></span>
            </Link>
            {visible.map((i) => {
                const active = i.exact ? url === i.href : [i.href, ...('also' in i ? i.also ?? [] : [])].some((h) => url.startsWith(h));
                return (
                    <Link key={i.href} href={i.href} aria-current={active ? 'page' : undefined}
                        className={cx('flex items-center gap-2.5 rounded-ee px-2.5 py-2 text-sm', active ? 'bg-ee-cyan/10 text-ee-cyan' : 'text-ee-muted hover:bg-ee-raised hover:text-ee-text')}>
                        <i.icon className="size-4" aria-hidden />{i.label}
                    </Link>
                );
            })}
            <div className="mt-auto border-t border-ee-border pt-3 text-xs">
                <p className="truncate px-2.5 text-ee-text">{admin?.name}</p>
                <p className="px-2.5 text-ee-faint">{humanize(admin?.role)}</p>
                <button onClick={() => router.post('/admin/logout')} className="mt-2 flex w-full items-center gap-2 rounded-ee px-2.5 py-2 text-ee-muted hover:bg-ee-raised hover:text-ee-text"><LogOut className="size-4" />Sign out</button>
            </div>
        </nav>
    );

    return (
        <div className="min-h-screen lg:grid lg:grid-cols-[232px_1fr]">
            <Head title={title} />
            <aside className="sticky top-0 hidden h-screen border-r border-ee-border bg-ee-surface lg:block">{sidebar}</aside>
            {open && (
                <div className="fixed inset-0 z-40 bg-black/60 lg:hidden" onClick={() => setOpen(false)}>
                    <aside className="h-full w-64 border-r border-ee-border bg-ee-surface" onClick={(e) => e.stopPropagation()}>{sidebar}</aside>
                </div>
            )}
            <div className="min-w-0">
                <header className="sticky top-0 z-30 flex h-14 box-content pt-[env(safe-area-inset-top)] items-center gap-3 border-b border-ee-border bg-ee-bg/90 px-4 backdrop-blur lg:px-6">
                    <button className="rounded p-1 text-ee-muted lg:hidden" onClick={() => setOpen(!open)} aria-label="Menu">{open ? <X className="size-5" /> : <Menu className="size-5" />}</button>
                    <h1 className="truncate font-display text-lg font-semibold">{title}</h1>
                    <div className="ml-auto flex items-center gap-2">{actions}</div>
                </header>
                {vEnv && vEnv !== 'production' && (
                    <div role="status" className={vEnv === 'mock' ? 'border-b border-ee-amber/40 bg-ee-amber/10 px-4 py-2 text-sm text-ee-amber lg:px-6' : 'border-b border-ee-cyan/30 bg-ee-cyan/5 px-4 py-2 text-sm text-ee-cyan lg:px-6'}>
                        {vEnv === 'mock'
                            ? <>Customer checks are in <b>mock mode</b>: no provider is called and every run gets a fake response. Set <code className="font-mono">VERIFICATION_ENVIRONMENT=test</code> (or <code className="font-mono">production</code>) in <code className="font-mono">backend/.env</code> to call real providers.</>
                            : <>Customer checks call providers with each check's <b>Test credentials</b>. Switch <code className="font-mono">VERIFICATION_ENVIRONMENT</code> to <code className="font-mono">production</code> when you go live.</>}
                    </div>
                )}
                <main className="p-4 lg:p-6">
                    <Flash />
                    {children}
                </main>
            </div>
        </div>
    );
}
