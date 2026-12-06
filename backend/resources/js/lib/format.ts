export function formatDate(iso?: string | null, withTime = true): string {
    if (!iso) return '—';
    const d = new Date(iso);
    return d.toLocaleString('en-IN', withTime
        ? { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }
        : { day: '2-digit', month: 'short', year: 'numeric' });
}

export function rupeesToPaise(input: string): number | null {
    const clean = input.replace(/[,₹\s]/g, '');
    if (!/^\d+(\.\d{1,2})?$/.test(clean)) return null;
    const [r, p = ''] = clean.split('.');
    return parseInt(r, 10) * 100 + parseInt((p + '00').slice(0, 2), 10);
}

export function formatPaise(paise: number): string {
    const sign = paise < 0 ? '-' : '';
    const abs = Math.abs(paise);
    return `${sign}₹${Math.floor(abs / 100).toLocaleString('en-IN')}.${String(abs % 100).padStart(2, '0')}`;
}

export function humanize(s?: string | null): string {
    if (!s) return '';
    return s.replace(/_/g, ' ').replace(/^\w/, (c) => c.toUpperCase());
}
