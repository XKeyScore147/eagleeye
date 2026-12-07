import { Head, Link, router, usePage } from '@inertiajs/react';
import { Activity, ChevronDown, Home, LogOut, ScanSearch, User, Wallet } from 'lucide-react';
import { ReactNode, useEffect, useState } from 'react';
import { EagleMark, Wordmark } from '@/Components/Brand';
import Flash from '@/Components/Flash';
import InstallPrompt from '@/Components/InstallPrompt';
import { Badge, cx, statusTone } from '@/Components/ui';
import { SharedProps } from '@/types';

const nav = [
    { href: '/', label: 'Home', icon: Home, match: (u: string) => u === '/' },
    { href: '/checks', label: 'Checks', icon: ScanSearch, match: (u: string) => u.startsWith('/checks') || u.startsWith('/runs') },
    { href: '/wallet', label: 'Wallet', icon: Wallet, match: (u: string) => u.startsWith('/wallet') },
    { href: '/activity', label: 'Activity', icon: Activity, match: (u: string) => u.startsWith('/activity') },
];

export default function PortalLayout({ title, children }: { title: string; children: ReactNode }) {
    const { user, app } = usePage<SharedProps>().props;
    const url = usePage().url.split('?')[0];
    const [menu, setMenu] = useState(false);
    const typing = useTyping();

    return (
        <div className="min-h-dvh pb-[calc(4.5rem+env(safe-area-inset-bottom))] md:pb-0">
            <Head title={title} />
            <a href="#main" className="sr-only focus:not-sr-only focus:absolute focus:z-50 focus:m-2 focus:rounded focus:bg-ee-cyan focus:px-3 focus:py-2 focus:text-ee-ink">Skip to content</a>
            <header className="sticky top-0 z-30 border-b border-ee-border bg-ee-bg pt-[env(safe-area-inset-top)]">
                <div className="mx-auto flex h-16 max-w-6xl items-center gap-6 px-4">
                    <Link href="/" className="flex items-center gap-2" aria-label="EagleEye home">
                        <EagleMark className="size-8" />
                        <Wordmark className="hidden h-5 sm:block" />
                    </Link>
                    <nav className="hidden flex-1 items-center gap-1 md:flex" aria-label="Primary">
                        {nav.map((n) => (
                            <Link key={n.href} href={n.href} prefetch={['hover', 'click']} cacheFor="10s" aria-current={n.match(url) ? 'page' : undefined}
                                className={cx('flex items-center gap-2 rounded-ee px-3 py-2 text-sm', n.match(url) ? 'bg-ee-cyan/10 text-ee-cyan' : 'text-ee-muted hover:text-ee-text')}>
                                <n.icon className="size-4" aria-hidden />{n.label}
                            </Link>
                        ))}
                    </nav>
                    <div className="relative ml-auto">
                        <button onClick={() => setMenu(!menu)} className="flex items-center gap-2 rounded-ee px-2 py-1.5 text-sm text-ee-muted hover:bg-ee-raised hover:text-ee-text" aria-haspopup="menu" aria-expanded={menu}>
                            <span className="flex size-8 items-center justify-center rounded-full border border-ee-border-strong bg-ee-raised font-display text-ee-cyan">{user?.name?.[0] ?? '?'}</span>
                            <span className="hidden max-w-40 truncate sm:block">{user?.name}</span>
                            <ChevronDown className="size-4" aria-hidden />
                        </button>
                        {menu && (
                            <div role="menu" className="absolute right-0 mt-2 w-60 rounded-ee border border-ee-border-strong bg-ee-surface p-1 shadow-xl">
                                <div className="px-3 py-2 text-xs text-ee-muted">
                                    <p className="truncate text-ee-text">{user?.email}</p>
                                    {user && <div className="mt-1.5"><Badge tone={statusTone(user.status)}>{user.status_label}</Badge></div>}
                                </div>
                                <Link href="/account" role="menuitem" className="flex items-center gap-2 rounded px-3 py-2 text-sm hover:bg-ee-raised"><User className="size-4" />Profile & security</Link>
                                <button role="menuitem" onClick={() => router.post('/logout')} className="flex w-full items-center gap-2 rounded px-3 py-2 text-left text-sm hover:bg-ee-raised"><LogOut className="size-4" />Sign out</button>
                            </div>
                        )}
                    </div>
                </div>
            </header>
            <main id="main" className="mx-auto max-w-6xl px-4 py-6">
                {app.notice && <div role="status" className="mb-4 whitespace-pre-line rounded-ee border border-ee-cyan/40 bg-ee-cyan/5 px-4 py-3 text-sm">{app.notice}</div>}
                <Flash />
                {url === '/' && <InstallPrompt />}
                {children}
                {(app.support?.email || app.support?.phone) && (
                    <p className="mt-10 text-center text-xs text-ee-muted">
                        Need help? {app.support.email && <a className="text-ee-cyan hover:underline" href={`mailto:${app.support.email}`}>{app.support.email}</a>}
                        {app.support.email && app.support.phone && ' · '}
                        {app.support.phone && <a className="text-ee-cyan hover:underline" href={`tel:${app.support.phone.replace(/[^\d+]/g, '')}`}>{app.support.phone}</a>}
                    </p>
                )}
            </main>
            {/* Mobile web: same four destinations as the app's bottom tabs. */}
            <nav className={cx('fixed inset-x-0 bottom-0 z-30 grid grid-cols-4 border-t border-ee-border bg-ee-bg pb-[env(safe-area-inset-bottom)] md:hidden', typing && 'hidden')} aria-label="Primary">
                {nav.map((n) => (
                    <Link key={n.href} href={n.href} prefetch={['hover', 'click']} cacheFor="10s" aria-current={n.match(url) ? 'page' : undefined}
                        className={cx('flex min-h-14 flex-col items-center justify-center gap-0.5 text-[11px]', n.match(url) ? 'text-ee-cyan' : 'text-ee-muted')}>
                        <n.icon className="size-5" aria-hidden />{n.label}
                    </Link>
                ))}
            </nav>
        </div>
    );
}

/** True while a text field has focus on a phone: the bottom tabs hide so they don't float above the keyboard. */
function useTyping() {
    const [typing, setTyping] = useState(false);
    useEffect(() => {
        const isField = (el: EventTarget | null) => el instanceof HTMLElement && el.matches('input:not([type=checkbox]):not([type=radio]):not([type=file]), textarea, select');
        const on = (e: FocusEvent) => isField(e.target) && setTyping(true);
        const off = () => setTimeout(() => setTyping(isField(document.activeElement)), 50);
        document.addEventListener('focusin', on);
        document.addEventListener('focusout', off);
        return () => { document.removeEventListener('focusin', on); document.removeEventListener('focusout', off); };
    }, []);
    return typing;
}
