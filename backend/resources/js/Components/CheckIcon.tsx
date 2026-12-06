import { BadgeCheck, Building2, Car, CreditCard, FileSearch, IdCard, Landmark, Receipt, ShieldCheck, UserSearch } from 'lucide-react';

/** Admin-configured icon names (Material-style) mapped to the icon set used in web and admin. */
const map: Record<string, typeof BadgeCheck> = {
    credit_card: CreditCard,
    badge: IdCard,
    domain: Building2,
    directions_car: Car,
    receipt_long: Receipt,
    account_balance: Landmark,
    person_search: UserSearch,
    verified: BadgeCheck,
    description: FileSearch,
};

export const ICON_CHOICES = Object.keys(map);

export default function CheckIcon({ name, className = 'size-5' }: { name?: string | null; className?: string }) {
    const Icon = (name && map[name]) || ShieldCheck;
    return <Icon className={className} aria-hidden />;
}
