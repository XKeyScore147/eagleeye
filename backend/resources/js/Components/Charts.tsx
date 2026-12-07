import { useState } from 'react';
import { cx } from '@/Components/ui';

/* Small, dependency-free charts for the admin dashboard. One shared y-axis per chart, a legend,
   and a hover/touch readout of the exact values. */

export type Series = { key: string; label: string; color: string };

const compactInr = (paise: number) => {
    const r = paise / 100;
    if (r >= 1e7) return `₹${(r / 1e7).toFixed(1).replace(/\.0$/, '')}Cr`;
    if (r >= 1e5) return `₹${(r / 1e5).toFixed(1).replace(/\.0$/, '')}L`;
    if (r >= 1e3) return `₹${(r / 1e3).toFixed(1).replace(/\.0$/, '')}k`;
    return `₹${Math.round(r)}`;
};
export const fullInr = (paise: number) => `₹${(paise / 100).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;

function niceMax(v: number) {
    if (v <= 0) return 1;
    const p = 10 ** Math.floor(Math.log10(v));
    return Math.ceil(v / p / (v / p > 5 ? 2 : 1)) * p * (v / p > 5 ? 2 : 1);
}

function Legend({ series }: { series: Series[] }) {
    return (
        <div className="mt-3 flex flex-wrap gap-x-4 gap-y-1 text-xs text-ee-muted">
            {series.map((s) => <span key={s.key} className="flex items-center gap-1.5"><span className="size-2.5 rounded-sm" style={{ background: s.color }} />{s.label}</span>)}
        </div>
    );
}

function Readout({ label, rows }: { label: string; rows: { label: string; color: string; value: string }[] }) {
    return (
        <div className="rounded-ee border border-ee-border-strong bg-ee-surface px-3 py-2 text-xs shadow-xl">
            <p className="mb-1 font-medium text-ee-text">{label}</p>
            {rows.map((r) => <p key={r.label} className="flex items-center gap-2 text-ee-muted"><span className="size-2 rounded-sm" style={{ background: r.color }} />{r.label}<span className="ml-auto pl-3 font-mono text-ee-text">{r.value}</span></p>)}
        </div>
    );
}

/** Lines over time for values in the same unit (here: rupees). */
export function TrendChart({ data, series, money = true, height = 180, label }: { data: Record<string, number | string>[]; series: Series[]; money?: boolean; height?: number; label: string }) {
    const [hover, setHover] = useState<number | null>(null);
    const n = data.length;
    const max = niceMax(Math.max(0, ...data.flatMap((d) => series.map((s) => Number(d[s.key]) || 0))));
    const fmt = money ? compactInr : (v: number) => String(v);
    const x = (i: number) => (n <= 1 ? 50 : (i / (n - 1)) * 100);
    const y = (v: number) => 100 - (v / max) * 100;
    const ticks = [0, 0.5, 1].map((f) => max * f);
    const pick = (clientX: number, el: HTMLElement) => {
        const r = el.getBoundingClientRect();
        setHover(Math.max(0, Math.min(n - 1, Math.round(((clientX - r.left) / r.width) * (n - 1)))));
    };
    const every = Math.max(1, Math.ceil(n / 6));

    return (
        <figure aria-label={label}>
            <div className="flex gap-2">
                <div className="flex flex-col justify-between py-0 text-right font-mono text-[10px] text-ee-faint" style={{ height }}>
                    {[...ticks].reverse().map((t) => <span key={t} className="-translate-y-1/2 first:translate-y-0 last:translate-y-0">{fmt(t)}</span>)}
                </div>
                <div className="relative min-w-0 flex-1" style={{ height }}
                    onMouseMove={(e) => pick(e.clientX, e.currentTarget)} onMouseLeave={() => setHover(null)}
                    onTouchStart={(e) => pick(e.touches[0].clientX, e.currentTarget)} onTouchMove={(e) => pick(e.touches[0].clientX, e.currentTarget)}>
                    <svg viewBox="0 0 100 100" preserveAspectRatio="none" className="absolute inset-0 h-full w-full overflow-visible" role="img" aria-hidden>
                        {ticks.map((t) => <line key={t} x1="0" x2="100" y1={y(t)} y2={y(t)} stroke="var(--color-ee-border)" strokeWidth="1" vectorEffect="non-scaling-stroke" />)}
                        {series.map((s) => (
                            <g key={s.key}>
                                <polygon points={`0,100 ${data.map((d, i) => `${x(i)},${y(Number(d[s.key]) || 0)}`).join(' ')} 100,100`} fill={s.color} opacity="0.08" />
                                <polyline points={data.map((d, i) => `${x(i)},${y(Number(d[s.key]) || 0)}`).join(' ')} fill="none" stroke={s.color} strokeWidth="2" vectorEffect="non-scaling-stroke" strokeLinejoin="round" />
                            </g>
                        ))}
                        {hover !== null && <line x1={x(hover)} x2={x(hover)} y1="0" y2="100" stroke="var(--color-ee-muted)" strokeWidth="1" strokeDasharray="3 3" vectorEffect="non-scaling-stroke" />}
                    </svg>
                    {hover !== null && series.map((s) => (
                        <span key={s.key} className="pointer-events-none absolute size-2.5 -translate-x-1/2 -translate-y-1/2 rounded-full border-2 border-ee-surface" style={{ left: `${x(hover)}%`, top: `${y(Number(data[hover][s.key]) || 0)}%`, background: s.color }} />
                    ))}
                    {hover !== null && (
                        <div className={cx('pointer-events-none absolute top-0 z-10', x(hover) > 60 ? '-translate-x-full pr-3' : 'pl-3')} style={{ left: `${x(hover)}%` }}>
                            <Readout label={String(data[hover].label)} rows={series.map((s) => ({ label: s.label, color: s.color, value: money ? fullInr(Number(data[hover][s.key]) || 0) : String(data[hover][s.key]) }))} />
                        </div>
                    )}
                </div>
            </div>
            <div className="mt-1.5 flex justify-between pl-10 text-[10px] text-ee-faint">
                {data.map((d, i) => <span key={i} className={i % every === 0 || i === n - 1 ? '' : 'hidden'}>{String(d.label)}</span>)}
            </div>
            <Legend series={series} />
        </figure>
    );
}

/** Stacked bars per period, e.g. checks by outcome. */
export function StackedBars({ data, series, height = 160, label }: { data: Record<string, number | string>[]; series: Series[]; height?: number; label: string }) {
    const [hover, setHover] = useState<number | null>(null);
    const total = (d: Record<string, number | string>) => series.reduce((a, s) => a + (Number(d[s.key]) || 0), 0);
    const max = niceMax(Math.max(0, ...data.map(total)));
    const every = Math.max(1, Math.ceil(data.length / 6));
    return (
        <figure aria-label={label}>
            <div className="relative flex items-end gap-[2px]" style={{ height }} onMouseLeave={() => setHover(null)}>
                {data.map((d, i) => {
                    const t = total(d);
                    return (
                        <div key={i} className="group relative flex h-full flex-1 items-end" onMouseEnter={() => setHover(i)} onTouchStart={() => setHover(i)}>
                            <div className={cx('flex w-full flex-col-reverse gap-[2px] overflow-hidden rounded-t-[3px]', hover !== null && hover !== i && 'opacity-50')} style={{ height: `${(t / max) * 100}%` }}>
                                {series.map((s) => (Number(d[s.key]) || 0) > 0 && <div key={s.key} style={{ flex: Number(d[s.key]), background: s.color }} />)}
                            </div>
                            {t === 0 && <div className="h-px w-full bg-ee-border" />}
                        </div>
                    );
                })}
                {hover !== null && (
                    <div className={cx('pointer-events-none absolute top-0 z-10', hover / data.length > 0.6 ? '-translate-x-full' : '')} style={{ left: `${((hover + (hover / data.length > 0.6 ? 0 : 1)) / data.length) * 100}%` }}>
                        <Readout label={`${data[hover].label} · ${total(data[hover])} total`} rows={series.map((s) => ({ label: s.label, color: s.color, value: String(data[hover][s.key]) }))} />
                    </div>
                )}
            </div>
            <div className="mt-1.5 flex justify-between text-[10px] text-ee-faint">
                {data.map((d, i) => <span key={i} className={i % every === 0 || i === data.length - 1 ? '' : 'hidden'}>{String(d.label)}</span>)}
            </div>
            <Legend series={series} />
        </figure>
    );
}
