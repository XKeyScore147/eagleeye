import { ChevronDown, ChevronRight, Search, Table2 } from 'lucide-react';
import { useMemo, useState } from 'react';
import { Button, Input, Mono, cx } from '@/Components/ui';

/**
 * "Choose what to show": a collapsible, searchable tree of a real provider response.
 * Tick a value to show it to the customer, turn a list of records into a table, or turn
 * any value into a Verified / No Match rule. Built for very large responses (credit
 * bureau reports): only expanded branches render, and lists show their first record.
 */

type Json = any;
export type ExplorerField = { key: string; path: string; label: string; section?: string; format: string; mask: string; outcomes: string[]; copyable?: boolean };
export type ExplorerTable = { path: string; label: string; max_rows: number; outcomes: string[]; columns: { path: string; label: string; format: string; mask?: string }[] };
export type ExplorerRule = { outcome: 'verified' | 'no_match' | 'failed'; match: 'all' | 'any'; conditions: { path: string; op: string; value?: Json }[] };
export type ExplorerSchema = { reference_path?: string; fields: ExplorerField[]; repeatables: ExplorerTable[] };

type Node = {
    id: string; path: string; key: string; depth: number; parent: string | null;
    kind: 'object' | 'array' | 'value'; value?: Json; size?: number;
    /** For arrays: are the items records (objects)? */
    records?: boolean;
    /** Path of the nearest enclosing array that is shown as a table, and this node's path relative to one item. */
    inArray?: { arrayPath: string; relative: string } | null;
};

const WRAPPERS = new Set(['data', 'result', 'results', 'response', 'payload', 'body', 'details', 'output', 'report']);
const ACRONYMS: Record<string, string> = { pan: 'PAN', dob: 'DOB', id: 'ID', ifsc: 'IFSC', gst: 'GST', gstin: 'GSTIN', emi: 'EMI', dpd: 'DPD', cibil: 'CIBIL', rc: 'RC', din: 'DIN', cin: 'CIN', kyc: 'KYC', no: 'No.', uan: 'UAN', upi: 'UPI', url: 'URL', otp: 'OTP' };

export function humanize(key: string): string {
    const words = key.replace(/\[\d+\]/g, '').replace(/([a-z0-9])([A-Z])/g, '$1 $2').replace(/([a-zA-Z])(\d)/g, '$1 $2').split(/[\s_\-.]+/).filter(Boolean);
    if (!words.length) return 'Value';
    return words.map((w, i) => ACRONYMS[w.toLowerCase()] ?? (i === 0 ? w.charAt(0).toUpperCase() + w.slice(1).toLowerCase() : w.toLowerCase())).join(' ');
}

const isRedacted = (v: Json) => typeof v === 'string' && /^\[(redacted|PAN|MOBILE|EMAIL|ID-12|KEY|null)/.test(v);

export function inferFormat(key: string, value: Json): string {
    const k = key.toLowerCase();
    if (typeof value === 'boolean') return 'boolean';
    if (Array.isArray(value)) return 'list';
    const s = typeof value === 'string' ? value : '';
    if (/(date|dob|_on$|_at$|dt$|opened|closed|reported|birth)/.test(k) && (isRedacted(value) || /^\d{4}-\d{2}-\d{2}|^\d{2}[-/]\d{2}[-/]\d{4}/.test(s))) return /\d{2}:\d{2}/.test(s) ? 'datetime' : 'date';
    const numeric = typeof value === 'number' || /^-?\d+(\.\d+)?$/.test(s);
    // Counts and scores are numbers even when the key mentions money ("overdueAccounts", "enquiriesLast30Days").
    if (numeric && /(count|accounts|enquiries|inquiries|days|months|years|score|age|number_?of|^no_?of|^num|tenure)/.test(k)) return 'number';
    if (/(amount|balance|limit|emi|salary|income|overdue|outstanding|sanction|premium|price|fee|value_?inr|loan_?amt)/.test(k) && (typeof value === 'number' || /^-?\d+(\.\d+)?$/.test(s))) return 'currency_rupees';
    if (/(^|_)(pan|ifsc|gstin|cin|rc|vehicle|registration)(_|$)|pan_?n(o|umber)/.test(k)) return 'uppercase';
    if (typeof value === 'number') return 'number';
    return 'text';
}

export function inferMask(key: string): string {
    const k = key.toLowerCase();
    if (/(mobile|phone|msisdn|contact_?no)/.test(k)) return 'last4';
    if (/e?mail/.test(k)) return 'email';
    if (/(account|acct|acc)_?(no|num|number)|aadhaa?r|card_?(no|number)/.test(k)) return 'last4';
    return 'none';
}

const seg = (key: string) => (/^[A-Za-z_][A-Za-z0-9_]*$/.test(key) ? `.${key}` : `['${key}']`);

/** Flatten the response into nodes. Lists contribute only their first item (representative). */
function flatten(body: Json, tables: Set<string>): Node[] {
    const out: Node[] = [];
    const visit = (v: Json, key: string, path: string, depth: number, parent: string | null, inArray: Node['inArray']) => {
        const id = path;
        if (Array.isArray(v)) {
            const records = v.length > 0 && v.every((x) => x && typeof x === 'object' && !Array.isArray(x));
            const scalars = v.every((x) => x === null || typeof x !== 'object');
            out.push({ id, path, key, depth, parent, kind: scalars ? 'value' : 'array', value: scalars ? v : undefined, size: v.length, records, inArray });
            if (!scalars && v.length) {
                const itemPath = `${path}[0]`;
                const childArray = tables.has(path) ? { arrayPath: path, relative: '$' } : inArray ? { ...inArray, relative: `${inArray.relative}[0]` } : null;
                visit(v[0], `[0]`, itemPath, depth + 1, id, childArray);
            }
            return;
        }
        if (v && typeof v === 'object') {
            const entries = Object.entries(v);
            out.push({ id, path, key, depth, parent, kind: 'object', size: entries.length, inArray });
            for (const [k, child] of entries) {
                visit(child, k, `${path}${seg(k)}`, depth + 1, id, inArray ? { ...inArray, relative: `${inArray.relative}${seg(k)}` } : null);
            }
            return;
        }
        out.push({ id, path, key, depth, parent, kind: 'value', value: v, inArray });
    };
    if (body && typeof body === 'object') {
        for (const [k, child] of Object.entries(body)) visit(child, k, `$${seg(k)}`, 0, null, null);
    }
    return out;
}

function preview(v: Json): string {
    if (v === null) return 'null';
    if (Array.isArray(v)) return v.map((x) => String(x)).join(', ').slice(0, 80);
    const s = typeof v === 'string' ? `"${v}"` : String(v);
    return s.length > 80 ? s.slice(0, 77) + '…' : s;
}

export default function ResponseExplorer({ body, source, savedAt, schema, rules, readOnly, onSchema, onRules }: {
    body: Json; source?: string; savedAt?: string; schema: ExplorerSchema; rules: ExplorerRule[]; readOnly: boolean;
    onSchema: (fn: (s: ExplorerSchema) => void) => void; onRules: (fn: (r: ExplorerRule[]) => void) => void;
}) {
    const tables = useMemo(() => new Set(schema.repeatables.map((r) => r.path)), [schema.repeatables]);
    const nodes = useMemo(() => flatten(body, tables), [body, tables]);
    const byId = useMemo(() => new Map(nodes.map((n) => [n.id, n])), [nodes]);
    const leafCount = useMemo(() => nodes.filter((n) => n.kind === 'value').length, [nodes]);
    const big = nodes.length > 400;
    const [open, setOpen] = useState<Set<string>>(() => new Set(nodes.filter((n) => n.kind !== 'value' && (n.depth === 0 || (!big && n.depth < 3))).map((n) => n.id)));
    const [query, setQuery] = useState('');
    const [onlySelected, setOnlySelected] = useState(false);
    const [menu, setMenu] = useState<string | null>(null);

    const selected = useMemo(() => new Set(schema.fields.map((f) => f.path)), [schema.fields]);
    const columnSet = useMemo(() => {
        const m = new Map<string, Set<string>>();
        schema.repeatables.forEach((t) => m.set(t.path, new Set(t.columns.map((c) => c.path))));
        return m;
    }, [schema.repeatables]);

    const ancestors = (n: Node) => { const a: string[] = []; let p = n.parent; while (p) { a.push(p); p = byId.get(p)?.parent ?? null; } return a; };

    // Which nodes are visible: expanded branches, or search/selected matches with their ancestors.
    const { visible, matchCount } = useMemo(() => {
        const q = query.trim().toLowerCase();
        if (!q && !onlySelected) {
            return { visible: nodes.filter((n) => ancestors(n).every((a) => open.has(a))), matchCount: 0 };
        }
        const keep = new Set<string>();
        let count = 0;
        for (const n of nodes) {
            const isSel = selected.has(n.path) || (n.inArray && columnSet.get(n.inArray.arrayPath)?.has(n.inArray.relative)) || tables.has(n.path);
            const hit = q ? (n.key.toLowerCase().includes(q) || n.path.toLowerCase().includes(q) || (n.kind === 'value' && preview(n.value).toLowerCase().includes(q))) : true;
            if (hit && (!onlySelected || isSel)) {
                if (++count > 500) break;
                keep.add(n.id);
                ancestors(n).forEach((a) => keep.add(a));
            }
        }
        return { visible: nodes.filter((n) => keep.has(n.id)), matchCount: count };
    }, [nodes, open, query, onlySelected, selected, columnSet, tables]);

    const sectionFor = (n: Node): string | undefined => {
        let p = n.parent ? byId.get(n.parent) : undefined;
        while (p && (p.key.startsWith('[') || WRAPPERS.has(p.key.toLowerCase()))) p = p.parent ? byId.get(p.parent) : undefined;
        return p ? humanize(p.key) : undefined;
    };

    const toggleField = (n: Node, on: boolean) => onSchema((s) => {
        if (on) {
            if (!s.fields.some((f) => f.path === n.path)) {
                const base = n.key.replace(/\[\d+\]/g, '');
                const keys = new Set(s.fields.map((f) => f.key));
                let key = base.toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_|_$/g, '').slice(0, 40) || 'field';
                for (let i = 2; keys.has(key); i++) key = `${key}_${i}`;
                s.fields.push({ key, path: n.path, label: humanize(base), section: sectionFor(n), format: inferFormat(base, n.value), mask: inferMask(base), outcomes: ['verified'], copyable: /pan|number|_no$|id$/i.test(base) && !inferMask(base).startsWith('last') });
            }
        } else {
            s.fields = s.fields.filter((f) => f.path !== n.path);
        }
    });

    const showAll = (n: Node) => onSchema((s) => {
        const section = humanize(n.key);
        const keys = new Set(s.fields.map((f) => f.key));
        nodes.filter((c) => c.parent === n.id && c.kind === 'value').forEach((c) => {
            if (s.fields.some((f) => f.path === c.path)) return;
            let key = c.key.toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_|_$/g, '').slice(0, 40) || 'field';
            for (let i = 2; keys.has(key); i++) key = `${key}_${i}`;
            keys.add(key);
            s.fields.push({ key, path: c.path, label: humanize(c.key), section: WRAPPERS.has(n.key.toLowerCase()) ? undefined : section, format: inferFormat(c.key, c.value), mask: inferMask(c.key), outcomes: ['verified'] });
        });
    });

    const toggleTable = (n: Node, on: boolean) => onSchema((s) => {
        if (!on) { s.repeatables = s.repeatables.filter((t) => t.path !== n.path); return; }
        if (s.repeatables.some((t) => t.path === n.path)) return;
        const item = nodes.find((c) => c.parent === n.id);
        const cols = item ? nodes.filter((c) => c.parent === item.id && c.kind === 'value').slice(0, 6) : [];
        s.repeatables.push({ path: n.path, label: humanize(n.key), max_rows: 50, outcomes: ['verified'], columns: cols.map((c) => ({ path: `$${seg(c.key)}`, label: humanize(c.key), format: inferFormat(c.key, c.value), mask: inferMask(c.key) })) });
        setOpen((o) => new Set([...o, n.id, ...(item ? [item.id] : [])]));
    });

    const toggleColumn = (n: Node, on: boolean) => onSchema((s) => {
        const t = s.repeatables.find((x) => x.path === n.inArray!.arrayPath);
        if (!t) return;
        if (on) { if (!t.columns.some((c) => c.path === n.inArray!.relative)) t.columns.push({ path: n.inArray!.relative, label: humanize(n.key), format: inferFormat(n.key, n.value), mask: inferMask(n.key) }); }
        else t.columns = t.columns.filter((c) => c.path !== n.inArray!.relative);
    });

    const addRule = (outcome: 'verified' | 'no_match', cond: { path: string; op: string; value?: Json }) => {
        onRules((r) => {
            const existing = r.find((x) => x.outcome === outcome && x.match === 'all');
            if (existing) { if (!existing.conditions.some((c) => c.path === cond.path && c.op === cond.op)) existing.conditions.push(cond); }
            else r.push({ outcome, match: 'all', conditions: [cond] });
        });
        setMenu(null);
    };

    const expandAll = () => setOpen(new Set(nodes.filter((n) => n.kind !== 'value').map((n) => n.id)));
    const collapseAll = () => setOpen(new Set(nodes.filter((n) => n.depth === 0 && n.kind !== 'value').map((n) => n.id)));
    const shownCount = schema.fields.length + schema.repeatables.length;

    return (
        <div className="space-y-3">
            <div className="flex flex-wrap items-center gap-2 text-xs text-ee-muted">
                <span>From the latest test response{source ? ` (${source})` : ''}{savedAt ? ` · ${new Date(savedAt).toLocaleString()}` : ''} · {leafCount.toLocaleString()} values</span>
                <span className="ml-auto">{shownCount} shown to the customer</span>
            </div>
            <div className="flex flex-wrap items-center gap-2">
                <div className="relative min-w-56 flex-1">
                    <Search className="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-ee-faint" />
                    <Input className="pl-9" placeholder="Search keys or values, e.g. score, account, pan" value={query} onChange={(e) => setQuery(e.target.value)} aria-label="Search the response" />
                </div>
                <label className="flex items-center gap-2 text-sm text-ee-muted"><input type="checkbox" className="accent-[var(--color-ee-cyan)]" checked={onlySelected} onChange={(e) => setOnlySelected(e.target.checked)} />Only shown</label>
                <Button size="sm" variant="ghost" onClick={expandAll}>Expand all</Button>
                <Button size="sm" variant="ghost" onClick={collapseAll}>Collapse</Button>
            </div>
            {query && <p className="text-xs text-ee-muted">{matchCount > 500 ? 'Showing the first 500 matches. Refine the search.' : `${matchCount} match${matchCount === 1 ? '' : 'es'}`}</p>}

            <div role="tree" aria-label="Provider response" className="max-h-[640px] overflow-auto rounded-ee border border-ee-border bg-ee-bg/60 py-1 font-mono text-xs">
                {visible.length === 0 && <p className="p-4 font-sans text-sm text-ee-muted">Nothing matches.</p>}
                {visible.map((n) => {
                    const isOpen = open.has(n.id) || !!query || onlySelected;
                    const column = n.inArray && columnSet.has(n.inArray.arrayPath);
                    const checked = column ? !!columnSet.get(n.inArray!.arrayPath)?.has(n.inArray!.relative) : selected.has(n.path);
                    const isTable = tables.has(n.path);
                    const firstOfMany = n.key === '[0]' && n.parent ? byId.get(n.parent)?.size : undefined;
                    return (
                        <div key={n.id} role="treeitem" aria-expanded={n.kind !== 'value' ? isOpen : undefined} aria-selected={checked}
                            className={cx('group flex min-h-8 items-center gap-2 pr-2 hover:bg-ee-raised/60', checked && 'bg-ee-cyan/5')} style={{ paddingLeft: 8 + n.depth * 18 }}>
                            {n.kind === 'value' ? (
                                <input type="checkbox" disabled={readOnly} className="size-4 shrink-0 accent-[var(--color-ee-cyan)]" checked={checked}
                                    aria-label={`${column ? 'Table column' : 'Show'} ${n.key}`}
                                    onChange={(e) => (column ? toggleColumn(n, e.target.checked) : toggleField(n, e.target.checked))} />
                            ) : (
                                <button type="button" className="grid size-4 shrink-0 place-items-center text-ee-muted" aria-label={isOpen ? 'Collapse' : 'Expand'}
                                    onClick={() => setOpen((o) => { const s = new Set(o); s.has(n.id) ? s.delete(n.id) : s.add(n.id); return s; })}>
                                    {isOpen ? <ChevronDown className="size-4" /> : <ChevronRight className="size-4" />}
                                </button>
                            )}
                            <span className={cx('shrink-0', n.kind === 'value' ? 'text-ee-text' : 'text-ee-cyan')} title={n.path}>{n.key}</span>
                            {n.kind === 'object' && <span className="text-ee-faint">{`{${n.size}}`}{firstOfMany ? ` · first of ${firstOfMany.toLocaleString()} records${n.inArray ? '' : ''}` : ''}</span>}
                            {n.kind === 'array' && <span className="text-ee-faint">[{n.size!.toLocaleString()} {n.records ? 'records' : 'items'}]</span>}
                            {n.kind === 'value' && <span className={cx('min-w-0 truncate', isRedacted(n.value) ? 'text-ee-faint italic' : 'text-ee-muted')}>{Array.isArray(n.value) ? `[${n.value.length}] ` : ''}{preview(n.value)}</span>}
                            {column && n.kind === 'value' && <span className="shrink-0 rounded border border-ee-border px-1 text-[10px] text-ee-faint">column</span>}
                            {!column && n.inArray === null && n.kind === 'value' && n.path.includes('[0]') && <span className="shrink-0 text-[10px] text-ee-faint">first record only</span>}

                            <span className="ml-auto flex shrink-0 items-center gap-1 opacity-70 group-hover:opacity-100">
                                {!readOnly && n.kind === 'object' && !n.key.startsWith('[') && <button type="button" className="rounded px-2 py-0.5 font-sans text-[11px] text-ee-cyan hover:bg-ee-cyan/10" onClick={() => showAll(n)}>Show all values here</button>}
                                {!readOnly && n.kind === 'array' && n.records && (
                                    <button type="button" className={cx('flex items-center gap-1 rounded px-2 py-0.5 font-sans text-[11px]', isTable ? 'bg-ee-cyan/10 text-ee-cyan' : 'text-ee-cyan hover:bg-ee-cyan/10')} onClick={() => toggleTable(n, !isTable)}>
                                        <Table2 className="size-3.5" />{isTable ? 'Shown as table · remove' : 'Show as table'}
                                    </button>
                                )}
                                {!readOnly && n.kind === 'value' && !n.inArray && (
                                    <span className="relative">
                                        <button type="button" className="rounded px-2 py-0.5 font-sans text-[11px] text-ee-muted hover:bg-ee-raised hover:text-ee-text" onClick={() => setMenu(menu === n.id ? null : n.id)} aria-haspopup="menu" aria-expanded={menu === n.id}>Rule…</button>
                                        {menu === n.id && (
                                            <span role="menu" className="absolute right-0 top-6 z-20 flex w-64 flex-col rounded-ee border border-ee-border bg-ee-surface p-1 font-sans text-xs shadow-lg">
                                                {!isRedacted(n.value) && !Array.isArray(n.value) && n.value !== null && <button role="menuitem" type="button" className="rounded px-2 py-1.5 text-left hover:bg-ee-raised" onClick={() => addRule('verified', { path: n.path, op: 'equals', value: n.value })}>Verified when this equals <Mono>{preview(n.value)}</Mono></button>}
                                                <button role="menuitem" type="button" className="rounded px-2 py-1.5 text-left hover:bg-ee-raised" onClick={() => addRule('verified', { path: n.path, op: 'exists' })}>Verified when this is present</button>
                                                {!isRedacted(n.value) && !Array.isArray(n.value) && n.value !== null && <button role="menuitem" type="button" className="rounded px-2 py-1.5 text-left hover:bg-ee-raised" onClick={() => addRule('no_match', { path: n.path, op: 'equals', value: n.value })}>No Match when this equals <Mono>{preview(n.value)}</Mono></button>}
                                                <button role="menuitem" type="button" className="rounded px-2 py-1.5 text-left hover:bg-ee-raised" onClick={() => addRule('no_match', { path: n.path, op: 'missing' })}>No Match when this is missing</button>
                                            </span>
                                        )}
                                    </span>
                                )}
                            </span>
                        </div>
                    );
                })}
            </div>
            <p className="text-xs text-ee-faint">Sensitive values (PAN, mobile, email, account numbers) are hidden here; customers see the real values. Lists show their first record, and tables use every record.</p>
            {rules.length > 0 && <p className="text-xs text-ee-muted">{rules.length} outcome rule{rules.length === 1 ? '' : 's'} set. Review them in Outcome rules.</p>}
        </div>
    );
}
