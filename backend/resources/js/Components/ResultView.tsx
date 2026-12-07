import { ResultField, ResultSection, Run } from '@/types';
import { formatDate } from '@/lib/format';
import { CheckCircle2, CircleSlash, Clock, XCircle } from 'lucide-react';
import { CopyButton, Mono, cx } from './ui';

const OUTCOME = {
    verified: { label: 'Verified', Icon: CheckCircle2, ring: 'border-ee-green/50 bg-ee-green/10', text: 'text-ee-green' },
    no_match: { label: 'No Match', Icon: CircleSlash, ring: 'border-ee-border-strong bg-ee-raised', text: 'text-ee-text' },
    failed: { label: 'Failed', Icon: XCircle, ring: 'border-ee-rose/50 bg-ee-rose/10', text: 'text-ee-rose' },
    pending: { label: 'In progress', Icon: Clock, ring: 'border-ee-amber/50 bg-ee-amber/10', text: 'text-ee-amber' },
} as const;

export function OutcomeHeader({ outcome, title, subtitle }: { outcome: keyof typeof OUTCOME; title?: string; subtitle?: string }) {
    const o = OUTCOME[outcome];
    return (
        <div className={cx('ee-arrive flex items-center gap-3 rounded-ee border p-4', o.ring)}>
            <o.Icon className={cx('size-9 shrink-0', o.text)} aria-hidden />
            <div>
                <p className={cx('font-display text-2xl font-semibold leading-tight', o.text)}>{o.label}</p>
                {title && <p className="text-sm text-ee-text">{title}</p>}
                {subtitle && <p className="text-xs text-ee-muted">{subtitle}</p>}
            </div>
        </div>
    );
}

/** Consecutive fields with the same section are shown together under one heading. */
function groupBySection(fields: ResultField[]): { section?: string; fields: ResultField[] }[] {
    const groups: { section?: string; fields: ResultField[] }[] = [];
    for (const f of fields) {
        const last = groups[groups.length - 1];
        if (last && last.section === f.section) last.fields.push(f);
        else groups.push({ section: f.section, fields: [f] });
    }
    return groups;
}

export function ResultFields({ fields, rows, compact }: { fields: ResultField[]; rows?: ResultSection[]; compact?: boolean }) {
    return (
        <div className="space-y-4">
            {groupBySection(fields).map((g, gi) => (
                <div key={gi} className="space-y-2">
                    {g.section && <h3 className="font-display text-sm font-semibold">{g.section}</h3>}
                    <dl className="divide-y divide-ee-border rounded-ee border border-ee-border bg-ee-bg/60">
                        {g.fields.map((f, i) => (
                            <div key={i} className={cx('grid gap-1 px-4', compact ? 'grid-cols-1 py-2' : 'py-3 sm:grid-cols-[minmax(0,2fr)_minmax(0,3fr)] sm:gap-4')}>
                                <dt className="text-xs text-ee-muted sm:text-sm">{f.label}</dt>
                                <dd className="flex items-start gap-2 text-sm font-medium break-words text-ee-text">{f.value}{f.copyable && f.value !== '—' && <CopyButton value={f.value} />}</dd>
                            </div>
                        ))}
                    </dl>
                </div>
            ))}
            {(rows ?? []).map((section, si) => (
                <div key={si} className="space-y-2">
                    <h3 className="font-display text-sm font-semibold">{section.label}</h3>
                    {compact ? (
                        <div className="space-y-2">
                            {section.items.map((row, ri) => (
                                <dl key={ri} className="rounded-ee border border-ee-border bg-ee-bg/60 px-3 py-2 text-xs">
                                    {row.map((c, ci) => (
                                        <div key={ci} className="flex justify-between gap-3 py-0.5"><dt className="text-ee-muted">{c.label}</dt><dd className="text-right">{c.value}</dd></div>
                                    ))}
                                </dl>
                            ))}
                        </div>
                    ) : (
                        <div className="overflow-x-auto rounded-ee border border-ee-border">
                            <table className="w-full text-left text-sm">
                                <thead className="bg-ee-raised text-xs text-ee-muted">
                                    <tr>{section.columns.map((c, i) => <th key={i} className="px-3 py-2 font-medium">{c}</th>)}</tr>
                                </thead>
                                <tbody className="divide-y divide-ee-border">
                                    {section.items.map((row, ri) => (
                                        <tr key={ri}>{row.map((c, ci) => <td key={ci} className="px-3 py-2">{c.value}</td>)}</tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </div>
            ))}
        </div>
    );
}

/** Full result: outcome first, then mapped fields, amount charged and a copyable reference. */
export default function ResultView({ run, compact, admin }: { run: Run; compact?: boolean; admin?: boolean }) {
    const outcome = (run.outcome ?? 'pending') as keyof typeof OUTCOME;
    return (
        <div className="space-y-4">
            <OutcomeHeader
                outcome={outcome}
                title={run.check.name}
                subtitle={outcome === 'failed' ? run.failure?.message : outcome === 'no_match' ? 'The lookup completed and found no matching record.' : undefined}
            />
            {run.result && !admin && <p role="note" className="rounded-ee border border-ee-amber/40 bg-ee-amber/10 p-3 text-sm text-ee-amber">This result is shown only once. Copy or note what you need now: it will not be shown again after you leave this page.</p>}
            {run.result && <ResultFields fields={run.result.fields} rows={run.result.rows} compact={compact} />}
            {run.result_viewed && <p className="rounded-ee border border-ee-border bg-ee-surface p-3 text-sm text-ee-muted">This result was shown once{run.result_viewed_at ? ` on ${formatDate(run.result_viewed_at)}` : ''} and is not shown again. The record of the check stays in your history.</p>}
            {run.result_expired && <p className="text-sm text-ee-muted">This result is past its retention period and is no longer stored.</p>}
            <dl className="grid grid-cols-2 gap-3 text-sm">
                <div className="rounded-ee border border-ee-border bg-ee-surface p-3">
                    <dt className="text-xs text-ee-muted">Amount charged</dt>
                    <dd className={cx('font-display text-lg font-semibold', run.charged.paise === 0 && 'text-ee-muted')}>{run.charged.formatted}</dd>
                    {run.charged.paise === 0 && run.outcome === 'failed' && <dd className="text-xs text-ee-muted">Hold of {run.price.formatted} released</dd>}
                </div>
                <div className="rounded-ee border border-ee-border bg-ee-surface p-3">
                    <dt className="text-xs text-ee-muted">Reference ID</dt>
                    <dd className="flex flex-wrap items-center gap-1"><Mono className="text-ee-cyan">{run.reference}</Mono><CopyButton value={run.reference} /></dd>
                    <dd className="text-xs text-ee-muted">{formatDate(run.completed_at ?? run.created_at)}</dd>
                </div>
            </dl>
            {run.inputs.length > 0 && (
                <p className="text-xs text-ee-muted">
                    Checked: {run.inputs.map((i) => `${i.label} ${i.value}`).join(' · ')}
                </p>
            )}
        </div>
    );
}
