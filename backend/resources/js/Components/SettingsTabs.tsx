import { Link, usePage } from '@inertiajs/react';
import { cx } from '@/Components/ui';

const tabs = [
    { href: '/admin/settings/payments', label: 'Payments (Razorpay)' },
    { href: '/admin/delivery', label: 'OTP & Email' },
    { href: '/admin/settings/general', label: 'Sign-up & app' },
    { href: '/admin/team', label: 'Admin team' },
];

/** Tabs across the super admin settings pages. */
export default function SettingsTabs() {
    const url = usePage().url.split('?')[0];
    return (
        <nav aria-label="Settings" className="mb-6 flex flex-wrap gap-1 border-b border-ee-border">
            {tabs.map((t) => {
                const active = url.startsWith(t.href);
                return (
                    <Link key={t.href} href={t.href} aria-current={active ? 'page' : undefined}
                        className={cx('-mb-px border-b-2 px-3 py-2 text-sm', active ? 'border-ee-cyan text-ee-cyan' : 'border-transparent text-ee-muted hover:text-ee-text')}>
                        {t.label}
                    </Link>
                );
            })}
        </nav>
    );
}
