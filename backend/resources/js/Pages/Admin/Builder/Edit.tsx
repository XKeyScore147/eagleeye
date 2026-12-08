import { Link, router, useForm } from '@inertiajs/react';
import { AlertTriangle, ArrowDown, ArrowLeft, ArrowUp, CheckCircle2, ChevronDown, ChevronRight, Download, FileJson, History, Play, Plus, Rocket, Save, Trash2, Upload, Wand2 } from 'lucide-react';
import { ReactNode, useEffect, useMemo, useRef, useState } from 'react';
import AdminLayout from '@/Layouts/AdminLayout';
import CheckIcon from '@/Components/CheckIcon';
import DynamicForm from '@/Components/DynamicForm';
import MobileFrame from '@/Components/MobileFrame';
import ResponseExplorer, { ExplorerField, ExplorerRule, ExplorerSchema, ExplorerTable, ruleText, suggest, suggestedRules } from '@/Components/ResponseExplorer';
import { OutcomeHeader, ResultFields } from '@/Components/ResultView';
import { Alert, Badge, Button, Card, Checkbox, Field, Input, Modal, Mono, Select, Table, Tabs, Td, Textarea, cx } from '@/Components/ui';
import { adminApi, apiError } from '@/lib/api';
import { diagnosticText, formatDate } from '@/lib/format';
import { FormField, ResultField, ResultSection } from '@/types';
import { CheckDetailsFields, DeleteCheckModal } from './Index';

type Json = any;
type Condition = { path: string; op: string; value?: Json };
type Rule = { outcome: 'verified' | 'no_match' | 'failed'; match: 'all' | 'any'; conditions: Condition[] };
type RespField = { key: string; path: string; label: string; section?: string; format: string; mask: string; outcomes: string[]; copyable?: boolean; show_when?: Condition | null };
type Version = {
    id: number; version: number; status: 'draft' | 'published' | 'archived';
    request_config: Json; form_schema: { fields: (FormField & Record<string, any>)[] } | null;
    response_schema: { reference_path?: string; fields: RespField[]; repeatables: Json[] } | null;
    outcome_rules: Rule[] | null; consent: { required: boolean; version: string; text: string; purpose_required: boolean } | null;
    test_credential_id: number | null; production_credential_id: number | null;
    sample_responses: Record<string, { status: number; body: Json; saved_at: string; source?: string }>;
    import_source_redacted: string | null; import_warnings: string[]; public_form: FormField[];
};
type Credential = { id: number; name: string; environment: 'test' | 'production'; keys: string[]; allowed_hosts: string[] };
type Props = {
    check: { id: number; slug: string; name: string; category_id: number | null; icon: string | null; description: string | null; default_price_paise: number; provider_cost_paise: number | null; provider_cost_basis: string; access_policy: string; daily_limit_per_user: number | null; monthly_limit_per_user: number | null; enabled: boolean; published_version_id: number | null };
    version: Version | null;
    versions: { id: number; version: number; status: string; published_at: string | null; published_by: string | null; price: string | null; requests: number }[];
    problems: string[];
    categories: { id: number; name: string }[];
    client_prices: { user_id: number; name: string | null; email: string | null; price: { paise: number; formatted: string }; granted: boolean }[];
    can_price: boolean;
    credentials: Credential[];
    meta: { field_types: string[]; formats: string[]; masks: string[]; ops: string[]; environment: string };
};
type TestResult = {
    ok: boolean; source?: string; input_errors?: Record<string, string[] | string> | null;
    request_preview: { method: string; url: string; query: Json; headers: Json; body_type: string; body: Json };
    response?: { status: number; transport_error: string | null; duration_ms: number | null; body: Json };
    paths?: string[];
    evaluation?: { outcome: string; failure_code: string | null; chargeable: boolean; matched_rule: number | null; diagnostic: unknown };
    result_preview?: { fields: ResultField[]; rows: ResultSection[]; outcome: string };
};

const STEPS = [
    { id: 'details', label: 'Details' },
    { id: 'import', label: 'Import cURL' },
    { id: 'request', label: 'Request & credentials' },
    { id: 'form', label: 'Build form' },
    { id: 'test', label: 'Test call' },
    { id: 'response', label: 'Choose what to show' },
    { id: 'outcomes', label: 'Outcome rules' },
    { id: 'publish', label: 'Publish & versions' },
] as const;
type Step = (typeof STEPS)[number]['id'];

const clone = <T,>(v: T): T => JSON.parse(JSON.stringify(v ?? null));
const slugKey = (s: string) => s.toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_|_$/g, '').slice(0, 40) || 'field';

function setAtPath(obj: Json, dotted: string, value: Json) {
    const parts = dotted.split('.');
    let node = obj;
    for (let i = 0; i < parts.length - 1; i++) {
        if (node[parts[i]] == null || typeof node[parts[i]] !== 'object') node[parts[i]] = {};
        node = node[parts[i]];
    }
    node[parts[parts.length - 1]] = value;
}

export default function Edit(props: Props) {
    const { check, version, versions, categories, credentials, meta } = props;
    const [step, setStep] = useState<Step>(version?.import_source_redacted || version?.status !== 'draft' ? 'form' : 'import');
    const [draft, setDraft] = useState<Version | null>(clone(version));
    const [problems, setProblems] = useState(props.problems);
    const [dirty, setDirty] = useState(false);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [paths, setPaths] = useState<string[]>([]);
    const [setupOpen, setSetupOpen] = useState(false);
    const [deleteOpen, setDeleteOpen] = useState(false);
    const readOnly = !draft || draft.status !== 'draft';

    useEffect(() => { setDraft(clone(version)); setProblems(props.problems); setDirty(false); }, [version?.id, version?.status]);

    const update = (fn: (d: Version) => void) => {
        if (readOnly) return;
        setDraft((d) => { const n = clone(d)!; fn(n); return n; });
        setDirty(true);
    };

    const save = async (): Promise<boolean> => {
        if (!draft || readOnly) return true;
        setSaving(true); setError(null);
        try {
            const { data } = await adminApi.put(`/admin/api-builder/versions/${draft.id}`, {
                request_config: draft.request_config, form_schema: draft.form_schema ?? { fields: [] }, response_schema: draft.response_schema ?? { fields: [], repeatables: [] },
                outcome_rules: draft.outcome_rules ?? [], consent: draft.consent, test_credential_id: draft.test_credential_id, production_credential_id: draft.production_credential_id,
            });
            setDraft(data.version); setProblems(data.problems); setDirty(false);
            return true;
        } catch (e: any) {
            const err = apiError(e);
            const msgs = e?.response?.data?.errors ? Object.values(e.response.data.errors).flat().join(' ') : err.message;
            setError(msgs);
            return false;
        } finally { setSaving(false); }
    };

    // Collect response paths from saved samples so the path picker works before a live test.
    useEffect(() => {
        const found = new Set<string>(paths);
        const walk = (n: Json, p: string) => {
            if (Array.isArray(n)) { n.length && walk(n[0], `${p}[0]`); return; }
            if (n && typeof n === 'object') { Object.entries(n).forEach(([k, v]) => walk(v, `${p}.${k}`)); return; }
            found.add(p);
        };
        Object.values(draft?.sample_responses ?? {}).forEach((s) => walk(s?.body, '$'));
        if (found.size !== paths.length) setPaths(Array.from(found).sort());
    }, [draft?.sample_responses]);

    return (
        <AdminLayout title={check.name} actions={
            <div className="flex items-center gap-2">
                {draft && <Badge tone={draft.status === 'draft' ? 'amber' : draft.status === 'published' ? 'green' : 'neutral'}>v{draft.version} · {draft.status}</Badge>}
                {dirty && <span className="text-xs text-ee-amber">Unsaved changes</span>}
                {draft && <Button size="sm" variant="ghost" onClick={() => setSetupOpen(true)}><FileJson className="size-4" />Setup file</Button>}
                {!readOnly && <Button size="sm" variant="secondary" onClick={save} loading={saving}><Save className="size-4" />Save draft</Button>}
                <Button size="sm" variant="ghost" aria-label="Delete check" onClick={() => setDeleteOpen(true)}><Trash2 className="size-4" /></Button>
            </div>
        }>
            <DeleteCheckModal check={deleteOpen ? check : null} onClose={() => setDeleteOpen(false)} />
            {draft && <SetupFileModal open={setupOpen} onClose={() => setSetupOpen(false)} draft={draft} readOnly={readOnly} dirty={dirty} save={save}
                onImported={(v, p) => { setDraft(v); setProblems(p); setDirty(false); router.reload({ only: ['check', 'problems', 'versions'] }); }} />}
            <Link href="/admin/api-builder" className="mb-4 inline-flex items-center gap-1 text-sm text-ee-muted hover:text-ee-cyan"><ArrowLeft className="size-4" />All checks</Link>
            {readOnly && draft && (
                <Alert tone="cyan" title={`Viewing published version ${draft.version}`}>
                    Published versions are locked so past results stay explainable. <button className="font-medium text-ee-cyan underline" onClick={() => router.post(`/admin/api-builder/${check.id}/drafts`)}>Create a draft</button> to make changes.
                </Alert>
            )}
            {error && <div className="mt-3"><Alert tone="rose">{error}</Alert></div>}

            <div className="mt-4 grid gap-6 2xl:grid-cols-[200px_minmax(0,1fr)_320px] xl:grid-cols-[180px_minmax(0,1fr)]">
                <nav aria-label="Builder steps" className="space-y-1">
                    {STEPS.map((s, i) => (
                        <button key={s.id} onClick={async () => { if (dirty) await save(); setStep(s.id); }}
                            className={cx('flex w-full items-center gap-2 rounded-ee px-3 py-2 text-left text-sm', step === s.id ? 'bg-ee-cyan/10 text-ee-cyan' : 'text-ee-muted hover:bg-ee-raised hover:text-ee-text')}>
                            <span className={cx('grid size-5 place-items-center rounded-full border text-[10px]', step === s.id ? 'border-ee-cyan' : 'border-ee-border-strong')}>{i + 1}</span>{s.label}
                        </button>
                    ))}
                </nav>

                <div className="min-w-0 space-y-6">
                    {step === 'details' && <><DetailsStep check={check} categories={categories} /><ClientPrices check={check} rows={props.client_prices} canPrice={props.can_price} /></>}
                    {!draft && step !== 'details' && <Card><p className="text-sm text-ee-muted">This check has no versions yet.</p><Button className="mt-3" onClick={() => router.post(`/admin/api-builder/${check.id}/drafts`)}>Create draft</Button></Card>}
                    {draft && step === 'import' && <ImportStep draft={draft} readOnly={readOnly} credentials={credentials} onImported={(v) => { setDraft(v); setDirty(false); router.reload({ only: ['credentials', 'problems'] }); }} onNext={() => setStep('request')} update={update} />}
                    {draft && step === 'request' && <RequestStep draft={draft} readOnly={readOnly} credentials={credentials} update={update} />}
                    {draft && step === 'form' && <FormStep draft={draft} readOnly={readOnly} types={meta.field_types} masks={meta.masks} update={update} />}
                    {draft && step === 'response' && <ResponseStep draft={draft} readOnly={readOnly} paths={paths} formats={meta.formats} masks={meta.masks} ops={meta.ops} update={update} onGoToTest={() => setStep('test')} />}
                    {draft && step === 'outcomes' && <OutcomeStep draft={draft} readOnly={readOnly} paths={paths} ops={meta.ops} update={update} />}
                    {draft && step === 'test' && <TestStep draft={draft} update={update} readOnly={readOnly} defaultEnv={meta.environment} beforeRun={save} onPaths={(p) => setPaths((old) => Array.from(new Set([...old, ...p])).sort())}
                        onResponse={(entry, saveAs) => setDraft((d) => d && ({ ...d, sample_responses: { ...(d.sample_responses ?? {}), latest: entry, ...(saveAs ? { [saveAs]: entry } : {}) } }))}
                        onNext={() => setStep('response')} />}
                    {step === 'publish' && <PublishStep check={check} draft={draft} problems={problems} versions={versions} dirty={dirty} save={save} />}
                </div>

                <aside className="hidden 2xl:block"><div className="sticky top-6"><LivePreview check={check} draft={draft} /></div></aside>
            </div>
            <div className="mt-8 2xl:hidden"><LivePreview check={check} draft={draft} /></div>
        </AdminLayout>
    );
}

/* ───────────── Step 1: details ───────────── */
function DetailsStep({ check, categories }: { check: Props['check']; categories: Props['categories'] }) {
    const form = useForm<Record<string, any>>({ ...check, slug_touched: true, default_price_rupees: String(check.default_price_paise / 100), provider_cost_rupees: check.provider_cost_paise != null ? String(check.provider_cost_paise / 100) : '' });
    return (
        <Card title="Check details" actions={<div className="flex items-center gap-3"><Checkbox label={check.enabled ? 'Enabled' : 'Disabled'} checked={check.enabled} onChange={(v) => router.post(`/admin/api-builder/${check.id}/toggle`, { enabled: v }, { preserveScroll: true })} /></div>}>
            <CheckDetailsFields form={form} categories={categories} />
            <p className="mt-3 text-xs text-ee-muted">A price change applies to new checks only. A user who opened the form at the old price is asked to confirm the new one before they are charged.</p>
            <div className="mt-4 flex justify-end"><Button loading={form.processing} onClick={() => form.put(`/admin/api-builder/${check.id}`, { preserveScroll: true })}>Save details</Button></div>
        </Card>
    );
}

/** Each client's own price for this check. The same setting as Users → client → Checks. */
function ClientPrices({ check, rows, canPrice }: { check: Props['check']; rows: Props['client_prices']; canPrice: boolean }) {
    const form = useForm({ email: '', price_rupees: '' as string });
    const save = (email: string, price: string | null) => router.post(`/admin/api-builder/${check.id}/client-prices`, { email, price_rupees: price }, { preserveScroll: true });
    return (
        <Card title={`Client prices (${rows.length})`}>
            <p className="mb-3 text-sm text-ee-muted">Clients listed here pay their own price for this check; everyone else pays the default {formatRupees(check.default_price_paise)}.</p>
            {rows.length > 0 && (
                <Table head={['Client', 'Price', '']}>
                    {rows.map((r) => (
                        <tr key={r.user_id}>
                            <Td><Link href={`/admin/users/${r.user_id}`} className="hover:text-ee-cyan"><span className="block font-medium">{r.name}</span><span className="text-xs text-ee-muted">{r.email}</span></Link>{!r.granted && <Badge tone="rose">Blocked</Badge>}</Td>
                            <Td className="font-display font-semibold">{r.price.formatted}</Td>
                            <Td>{canPrice && r.email && <Button size="sm" variant="ghost" onClick={() => save(r.email!, null)}><Trash2 className="size-4" />Use default</Button>}</Td>
                        </tr>
                    ))}
                </Table>
            )}
            {canPrice ? (
                <div className="mt-4 grid gap-3 sm:grid-cols-[minmax(0,1fr)_160px_auto] sm:items-end">
                    <Field label="Client email" htmlFor="cp-email" error={form.errors.email}><Input id="cp-email" type="email" value={form.data.email} onChange={(e) => form.setData('email', e.target.value)} placeholder="client@company.com" /></Field>
                    <Field label="Their price (₹)" htmlFor="cp-price" error={form.errors.price_rupees}><Input id="cp-price" inputMode="decimal" value={form.data.price_rupees} onChange={(e) => form.setData('price_rupees', e.target.value)} /></Field>
                    <Button loading={form.processing} disabled={!form.data.email || form.data.price_rupees === ''} onClick={() => form.post(`/admin/api-builder/${check.id}/client-prices`, { preserveScroll: true, onSuccess: () => form.reset() })}><Plus className="size-4" />Set price</Button>
                </div>
            ) : <p className="mt-3 text-xs text-ee-muted">You need pricing access to change client prices.</p>}
        </Card>
    );
}
const formatRupees = (paise: number) => `₹${(paise / 100).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;

/* ───────────── Step 2: import cURL ───────────── */
type Generated = { location: string; action: 'field' | 'existing_field' | 'reference' | 'constant'; key?: string; label?: string };

function ImportStep({ draft, readOnly, credentials, onImported, onNext, update }: { draft: Version; readOnly: boolean; credentials: Credential[]; onImported: (v: Version) => void; onNext: () => void; update: (fn: (d: Version) => void) => void }) {
    const [curl, setCurl] = useState('');
    const [env, setEnv] = useState<'test' | 'production'>('test');
    const [credentialId, setCredentialId] = useState<string>('');
    const [busy, setBusy] = useState(false);
    const [err, setErr] = useState<string | null>(null);
    const [generate, setGenerate] = useState(true);
    const [result, setResult] = useState<{ warnings: string[]; candidate_inputs: { location: string; sample: string }[]; generated: Generated[] } | null>(null);

    const run = async () => {
        setBusy(true); setErr(null);
        try {
            const { data } = await adminApi.post(`/admin/api-builder/versions/${draft.id}/import-curl`, { curl, environment: env, credential_id: credentialId || null, generate_form: generate });
            setResult({ warnings: data.warnings, candidate_inputs: data.candidate_inputs, generated: data.generated ?? [] });
            setCurl(''); // the raw command may contain secrets; it is not kept in the browser
            onImported(data.version);
        } catch (e: any) {
            setErr(e?.response?.data?.error?.message ?? Object.values(e?.response?.data?.errors ?? {}).flat().join(' ') ?? 'Import failed.');
        } finally { setBusy(false); }
    };

    const makeField = (c: { location: string; sample: string }) => update((d) => {
        const key = slugKey(c.location.split('.').pop()!);
        const fields = d.form_schema?.fields ?? [];
        if (!fields.some((f) => f.key === key)) fields.push({ key, label: key.replace(/_/g, ' ').replace(/\b\w/g, (m) => m.toUpperCase()), type: 'text', required: true, placeholder: c.sample, mask: 'none' } as any);
        d.form_schema = { fields };
        const [where, ...rest] = c.location.split('.');
        if (where === 'query') d.request_config.query[rest.join('.')] = `{{input.${key}}}`;
        else setAtPath(d.request_config.body, rest.join('.'), `{{input.${key}}}`);
    });

    return (
        <div className="space-y-6">
            <Card title="Import from cURL">
                <p className="mb-3 text-sm text-ee-muted">Paste the provider's sample cURL. EagleEye fills the method, URL, headers, query and body. API keys, tokens and passwords are moved into an encrypted credential and replaced with placeholders. The raw command is not stored.</p>
                <Textarea rows={8} className="font-mono text-xs" placeholder={"curl -X POST https://api.provider.com/v1/rc/details \\\n  -H 'x-api-key: …' -H 'Content-Type: application/json' \\\n  -d '{\"rc_number\":\"MH12AB1234\"}'"} value={curl} onChange={(e) => setCurl(e.target.value)} disabled={readOnly} spellCheck={false} autoComplete="off" />
                <div className="mt-4 grid gap-4 sm:grid-cols-2">
                    <Field label="These keys are for" htmlFor="env"><Select id="env" value={env} onChange={(e) => setEnv(e.target.value as any)} disabled={readOnly}><option value="test">Test environment</option><option value="production">Production environment</option></Select></Field>
                    <Field label="Store secrets in" htmlFor="cred"><Select id="cred" value={credentialId} onChange={(e) => setCredentialId(e.target.value)} disabled={readOnly}><option value="">New credential</option>{credentials.filter((c) => c.environment === env).map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}</Select></Field>
                </div>
                <div className="mt-4"><Checkbox label="Build the customer form from the sample values (recommended)" checked={generate} onChange={(v) => !readOnly && setGenerate(v)} /></div>
                {err && <div className="mt-3"><Alert tone="rose">{err}</Alert></div>}
                <div className="mt-4 flex justify-end"><Button onClick={run} loading={busy} disabled={readOnly || curl.trim().length < 10}><Upload className="size-4" />Import</Button></div>
            </Card>

            {(result?.warnings.length || draft.import_warnings.length) ? (
                <Alert tone="amber" title="Check these before testing">
                    <ul className="list-disc pl-5">{(result?.warnings ?? draft.import_warnings).map((w, i) => <li key={i}>{w}</li>)}</ul>
                </Alert>
            ) : null}

            {result && result.generated.length > 0 && (
                <Card title="What the import did">
                    <p className="mb-3 text-sm text-ee-muted">Each sample value now comes from the form, from EagleEye, or stays fixed. Sample values are not copied into the form. Review labels and validation in <strong>Build form</strong>.</p>
                    <Table head={['Location', 'Now sent as', '']}>
                        {result.generated.map((g) => {
                            const sample = result.candidate_inputs.find((c) => c.location === g.location);
                            return (
                                <tr key={g.location}>
                                    <Td mono>{g.location}</Td>
                                    <Td>
                                        {g.action === 'field' && <>New form field <strong>{g.label}</strong> <Mono>{`{{input.${g.key}}}`}</Mono></>}
                                        {g.action === 'existing_field' && <>Existing field <strong>{g.label}</strong> <Mono>{`{{input.${g.key}}}`}</Mono></>}
                                        {g.action === 'reference' && <>EagleEye check reference, unique for every check <Mono>{'{{meta.reference}}'}</Mono></>}
                                        {g.action === 'constant' && <>Fixed value, sent as in the sample</>}
                                    </Td>
                                    <Td>{g.action === 'constant' && sample && <Button size="sm" variant="secondary" onClick={() => makeField(sample)} disabled={readOnly}>Make form field</Button>}</Td>
                                </tr>
                            );
                        })}
                    </Table>
                </Card>
            )}

            {result && result.generated.length === 0 && result.candidate_inputs.length > 0 && (
                <Card title="Turn sample values into form fields">
                    <p className="mb-3 text-sm text-ee-muted">These literal values look like things the user should type. Make a field and EagleEye replaces the value with that field's input.</p>
                    <Table head={['Location', 'Sample value', '']}>
                        {result.candidate_inputs.map((c) => (
                            <tr key={c.location}><Td mono>{c.location}</Td><Td mono>{c.sample}</Td><Td><Button size="sm" variant="secondary" onClick={() => makeField(c)} disabled={readOnly}>Make form field</Button></Td></tr>
                        ))}
                    </Table>
                </Card>
            )}

            {result && (
                <div className="flex items-center justify-between gap-3 rounded-ee border border-ee-border bg-ee-surface p-4">
                    <p className="flex items-center gap-2 text-sm"><CheckCircle2 className="size-4 text-ee-green" />Imported. Next, check the request and choose the credentials.</p>
                    <Button onClick={onNext}>Continue<ChevronRight className="size-4" /></Button>
                </div>
            )}

            {draft.import_source_redacted && (
                <Card title="Last import (secrets redacted)"><pre className="overflow-x-auto rounded-ee bg-ee-bg p-3 font-mono text-xs text-ee-muted">{draft.import_source_redacted}</pre></Card>
            )}
        </div>
    );
}

/* ───────────── Step 3: request & credentials ───────────── */
function KeyValueEditor({ value, onChange, readOnly, label }: { value: Record<string, string>; onChange: (v: Record<string, string>) => void; readOnly: boolean; label: string }) {
    const rows = Object.entries(value ?? {});
    const set = (i: number, k: string, v: string) => { const r = [...rows]; r[i] = [k, v]; onChange(Object.fromEntries(r)); };
    return (
        <div className="space-y-2">
            <p className="text-sm font-medium">{label}</p>
            {rows.length > 0 && <div className="grid grid-cols-[minmax(0,2fr)_minmax(0,3fr)_2.25rem] gap-2 text-xs text-ee-muted"><span>Name</span><span>Value</span></div>}
            {rows.map(([k, v], i) => (
                <div key={i} className="grid grid-cols-[minmax(0,2fr)_minmax(0,3fr)_2.25rem] items-center gap-2">
                    <Input className="font-mono text-xs" value={k} onChange={(e) => set(i, e.target.value, v)} disabled={readOnly} aria-label={`${label} name`} />
                    <Input className="font-mono text-xs" value={typeof v === 'string' ? v : JSON.stringify(v)} onChange={(e) => set(i, k, e.target.value)} disabled={readOnly} aria-label={`${label} value`} />
                    {!readOnly && <Button variant="ghost" size="sm" aria-label="Remove" onClick={() => onChange(Object.fromEntries(rows.filter((_, j) => j !== i)))}><Trash2 className="size-4" /></Button>}
                </div>
            ))}
            {!readOnly && <Button size="sm" variant="ghost" onClick={() => onChange({ ...value, [`name_${rows.length + 1}`]: '' })}><Plus className="size-3.5" />Add</Button>}
        </div>
    );
}

function RequestStep({ draft, readOnly, credentials, update }: { draft: Version; readOnly: boolean; credentials: Credential[]; update: (fn: (d: Version) => void) => void }) {
    const rc = draft.request_config ?? {};
    const [bodyText, setBodyText] = useState(JSON.stringify(rc.body ?? {}, null, 2));
    const [bodyErr, setBodyErr] = useState<string | null>(null);
    const cred = (id: number | null) => credentials.find((c) => c.id === id);
    const host = (() => { try { return new URL(rc.url).hostname; } catch { return null; } })();
    return (
        <div className="space-y-6">
            <Card title="Request">
                <div className="grid gap-4 sm:grid-cols-[120px_minmax(0,1fr)]">
                    <Field label="Method" htmlFor="m"><Select id="m" value={rc.method} disabled={readOnly} onChange={(e) => update((d) => { d.request_config.method = e.target.value; })}>{['GET', 'POST', 'PUT', 'PATCH'].map((m) => <option key={m}>{m}</option>)}</Select></Field>
                    <Field label="URL" htmlFor="u" hint="HTTPS only. The host must be listed on the credential."><Input id="u" className="font-mono text-xs" value={rc.url ?? ''} disabled={readOnly} onChange={(e) => update((d) => { d.request_config.url = e.target.value; })} /></Field>
                </div>
                <div className="mt-4 grid gap-4 sm:grid-cols-3">
                    <Field label="Body type" htmlFor="bt"><Select id="bt" value={rc.body_type} disabled={readOnly} onChange={(e) => update((d) => { d.request_config.body_type = e.target.value; })}><option value="json">JSON</option><option value="form">Form encoded</option><option value="none">None</option></Select></Field>
                    <Field label="Timeout (seconds)" htmlFor="to"><Input id="to" inputMode="numeric" value={rc.timeout_seconds ?? 15} disabled={readOnly} onChange={(e) => update((d) => { d.request_config.timeout_seconds = Number(e.target.value) || 15; })} /></Field>
                    <Field label="Mock fixture" htmlFor="mf" hint="Used when the environment is mock."><Select id="mf" value={rc.mock_fixture ?? 'generic'} disabled={readOnly} onChange={(e) => update((d) => { d.request_config.mock_fixture = e.target.value; })}>{['generic', 'pan', 'din', 'rc'].map((f) => <option key={f}>{f}</option>)}</Select></Field>
                </div>
                <div className="mt-5 space-y-6">
                    <KeyValueEditor label="Headers" value={rc.headers ?? {}} readOnly={readOnly} onChange={(v) => update((d) => { d.request_config.headers = v; })} />
                    <KeyValueEditor label="Query parameters" value={rc.query ?? {}} readOnly={readOnly} onChange={(v) => update((d) => { d.request_config.query = v; })} />
                </div>
                {rc.body_type !== 'none' && (
                    <div className="mt-5">
                        <Field label="Body" htmlFor="body" error={bodyErr ?? undefined} hint={<>Placeholders: <Mono>{'{{input.key}}'}</Mono> <Mono>{'{{credential.key}}'}</Mono> <Mono>{'{{meta.reference}}'}</Mono></>}>
                            <Textarea id="body" rows={8} className="font-mono text-xs" value={bodyText} disabled={readOnly} spellCheck={false}
                                onChange={(e) => { setBodyText(e.target.value); try { const v = JSON.parse(e.target.value); setBodyErr(null); update((d) => { d.request_config.body = v; }); } catch { setBodyErr('Not valid JSON yet.'); } }} />
                        </Field>
                    </div>
                )}
            </Card>
            <Card title="Credentials">
                <div className="grid gap-4 sm:grid-cols-2">
                    {(['test', 'production'] as const).map((env) => {
                        const k = env === 'test' ? 'test_credential_id' : 'production_credential_id';
                        const c = cred(draft[k]);
                        return (
                            <div key={env} className="space-y-2">
                                <Field label={`${env === 'test' ? 'Test' : 'Production'} credential`} htmlFor={k}>
                                    <Select id={k} value={draft[k] ?? ''} disabled={readOnly} onChange={(e) => update((d) => { d[k] = e.target.value ? Number(e.target.value) : null; })}>
                                        <option value="">None</option>{credentials.filter((x) => x.environment === env).map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}
                                    </Select>
                                </Field>
                                {c && <p className="text-xs text-ee-muted">Keys: {c.keys.map((x) => <Mono key={x} className="mr-1">{x}</Mono>)}<br />Hosts: {c.allowed_hosts.join(', ')}</p>}
                                {c && host && !c.allowed_hosts.includes(host) && <p className="flex items-center gap-1 text-xs text-ee-amber"><AlertTriangle className="size-3.5" />{host} is not an approved host for this credential.</p>}
                            </div>
                        );
                    })}
                </div>
                <p className="mt-3 text-xs text-ee-muted">Secret values are encrypted and never shown. Manage them under <Link href="/admin/credentials" className="text-ee-cyan">Credentials</Link>.</p>
            </Card>
        </div>
    );
}

/* ───────────── Step 4: form builder ───────────── */
function FormStep({ draft, readOnly, types, masks, update }: { draft: Version; readOnly: boolean; types: string[]; masks: string[]; update: (fn: (d: Version) => void) => void }) {
    const fields = draft.form_schema?.fields ?? [];
    const [sel, setSel] = useState(0);
    const f = fields[sel];
    const setF = (k: string, v: any) => update((d) => { (d.form_schema!.fields[sel] as any)[k] = v === '' ? undefined : v; });
    const move = (i: number, dir: -1 | 1) => update((d) => { const a = d.form_schema!.fields; [a[i], a[i + dir]] = [a[i + dir], a[i]]; setSel(i + dir); });
    const consent = draft.consent ?? { required: false, version: '1', text: '', purpose_required: false };
    return (
        <div className="space-y-6">
            <Card title="Form fields" actions={!readOnly && <Button size="sm" onClick={() => update((d) => { d.form_schema = { fields: [...(d.form_schema?.fields ?? []), { key: `field_${fields.length + 1}`, label: 'New field', type: 'text', required: true } as any] }; setSel(fields.length); })}><Plus className="size-4" />Add field</Button>}>
                {fields.length === 0 ? <p className="text-sm text-ee-muted">No fields yet. Import a cURL and turn sample values into fields, or add one.</p> : (
                    <div className="grid grid-cols-1 gap-5 lg:grid-cols-[220px_minmax(0,1fr)]">
                        <ul className="space-y-1">
                            {fields.map((x, i) => (
                                <li key={i} className={cx('flex items-center gap-1 rounded-ee border px-2 py-1.5 text-sm', i === sel ? 'border-ee-cyan/60 bg-ee-cyan/5' : 'border-ee-border')}>
                                    <button className="flex-1 truncate text-left" onClick={() => setSel(i)}>{x.label}<span className="block font-mono text-[11px] text-ee-faint">{x.key} · {x.type}</span></button>
                                    {!readOnly && <>
                                        <button aria-label="Move up" disabled={i === 0} onClick={() => move(i, -1)} className="text-ee-muted disabled:opacity-30"><ArrowUp className="size-3.5" /></button>
                                        <button aria-label="Move down" disabled={i === fields.length - 1} onClick={() => move(i, 1)} className="text-ee-muted disabled:opacity-30"><ArrowDown className="size-3.5" /></button>
                                        <button aria-label="Remove field" onClick={() => { update((d) => { d.form_schema!.fields.splice(i, 1); }); setSel(0); }} className="text-ee-rose"><Trash2 className="size-3.5" /></button>
                                    </>}
                                </li>
                            ))}
                        </ul>
                        {f && (
                            <fieldset disabled={readOnly} className="grid gap-4 sm:grid-cols-2">
                                <Field label="Label" htmlFor="fl"><Input id="fl" value={f.label} onChange={(e) => setF('label', e.target.value)} /></Field>
                                <Field label="Key" htmlFor="fk" hint={<>Use as <Mono>{`{{input.${f.key}}}`}</Mono></>}><Input id="fk" className="font-mono" value={f.key} onChange={(e) => setF('key', slugKey(e.target.value))} /></Field>
                                <Field label="Type" htmlFor="ft"><Select id="ft" value={f.type} onChange={(e) => setF('type', e.target.value)}>{types.map((t) => <option key={t} value={t}>{t.replace('_', ' ')}</option>)}</Select></Field>
                                
                                <Field label="Placeholder" htmlFor="fp"><Input id="fp" value={f.placeholder ?? ''} onChange={(e) => setF('placeholder', e.target.value)} /></Field>
                                <Field label="Help text" htmlFor="fh"><Input id="fh" value={f.hint ?? ''} onChange={(e) => setF('hint', e.target.value)} /></Field>
                                {f.type !== 'checkbox' && f.type !== 'dropdown' && f.type !== 'date' && <>
                                    <Field label="Pattern (regex)" htmlFor="fre"><Input id="fre" className="font-mono text-xs" value={f.pattern ?? ''} onChange={(e) => setF('pattern', e.target.value)} /></Field>
                                    <Field label="Pattern error message" htmlFor="frm"><Input id="frm" value={f.pattern_message ?? ''} onChange={(e) => setF('pattern_message', e.target.value)} /></Field>
                                    <Field label="Min length" htmlFor="fmin"><Input id="fmin" inputMode="numeric" value={f.min_length ?? ''} onChange={(e) => setF('min_length', e.target.value ? Number(e.target.value) : '')} /></Field>
                                    <Field label="Max length" htmlFor="fmax"><Input id="fmax" inputMode="numeric" value={f.max_length ?? ''} onChange={(e) => setF('max_length', e.target.value ? Number(e.target.value) : '')} /></Field>
                                    <Field label="Transform" htmlFor="ftr"><Select id="ftr" value={f.transform ?? 'none'} onChange={(e) => setF('transform', e.target.value)}><option value="none">None</option><option value="uppercase">Uppercase</option><option value="lowercase">Lowercase</option></Select></Field>
                                    <div className="flex items-end pb-2"><Checkbox label="Strip spaces" checked={!!f.strip_spaces} onChange={(v) => setF('strip_spaces', v)} /></div>
                                </>}
                                {f.type === 'dropdown' && (
                                    <div className="sm:col-span-2"><Field label="Options (one per line: value|Label)" htmlFor="fo">
                                        <Textarea id="fo" rows={4} className="font-mono text-xs" value={(f.options ?? []).map((o) => `${o.value}|${o.label}`).join('\n')} onChange={(e) => setF('options', e.target.value.split('\n').filter(Boolean).map((l) => { const [v, ...rest] = l.split('|'); return { value: v.trim(), label: (rest.join('|') || v).trim() }; }))} />
                                    </Field></div>
                                )}
                                <Field label="Send as (optional)" htmlFor="fmt" hint="e.g. body.vehicle.rc or header.X-Id. Leave blank when a placeholder is used."><Input id="fmt" className="font-mono text-xs" value={f.maps_to ?? ''} onChange={(e) => setF('maps_to', e.target.value)} /></Field>
                                <div className="flex items-end pb-2"><Checkbox label="Required" checked={!!f.required} onChange={(v) => setF('required', v)} /></div>
                            </fieldset>
                        )}
                    </div>
                )}
            </Card>
            <Card title="Consent & purpose">
                <fieldset disabled={readOnly} className="space-y-3">
                    <Checkbox label="Require the user to confirm consent before running" checked={consent.required} onChange={(v) => update((d) => { d.consent = { ...consent, required: v }; })} />
                    {consent.required && <Field label="Consent text" htmlFor="ct"><Textarea id="ct" rows={2} value={consent.text} onChange={(e) => update((d) => { d.consent = { ...consent, text: e.target.value }; })} /></Field>}
                    <Checkbox label="Ask the user to state a purpose" checked={consent.purpose_required} onChange={(v) => update((d) => { d.consent = { ...consent, purpose_required: v }; })} />
                </fieldset>
            </Card>
        </div>
    );
}

/* ───────────── Step 5: response mapping ───────────── */
function PathInput({ value, onChange, paths, id }: { value: string; onChange: (v: string) => void; paths: string[]; id: string }) {
    return (<><Input id={id} list={`${id}-paths`} className="font-mono text-xs" value={value} onChange={(e) => onChange(e.target.value)} placeholder="$.data.name" /><datalist id={`${id}-paths`}>{paths.map((p) => <option key={p} value={p} />)}</datalist></>);
}

function ResponseStep({ draft, readOnly, paths, formats, masks, ops, update, onGoToTest }: { draft: Version; readOnly: boolean; paths: string[]; formats: string[]; masks: string[]; ops: string[]; update: (fn: (d: Version) => void) => void; onGoToTest: () => void }) {
    const schema = draft.response_schema ?? { fields: [], repeatables: [] };
    const ensure = (d: Version) => { d.response_schema ??= { fields: [], repeatables: [] }; d.response_schema.fields ??= []; d.response_schema.repeatables ??= []; return d.response_schema; };
    const [repText, setRepText] = useState(JSON.stringify(schema.repeatables ?? [], null, 2));
    const [repErr, setRepErr] = useState<string | null>(null);
    const repJson = JSON.stringify(schema.repeatables ?? []);
    useEffect(() => { try { if (JSON.stringify(JSON.parse(repText)) === repJson) return; } catch { /* replace invalid text */ } setRepText(JSON.stringify(schema.repeatables ?? [], null, 2)); setRepErr(null); }, [repJson]);
    const samples = draft.sample_responses ?? {};
    const sample = samples.latest ?? samples.success ?? samples.no_match ?? Object.values(samples)[0];
    const tables = (schema.repeatables ?? []) as ExplorerTable[];

    return (
        <div className="space-y-6">
            <Card title="Choose what to show">
                {sample && sample.body && typeof sample.body === 'object' ? (
                    <ResponseExplorer key={sample.saved_at} body={sample.body} source={sample.source} savedAt={sample.saved_at} readOnly={readOnly}
                        schema={{ reference_path: schema.reference_path, fields: schema.fields as ExplorerField[], repeatables: tables }}
                        rules={(draft.outcome_rules ?? []) as ExplorerRule[]}
                        onSchema={(fn) => update((d) => { const r = ensure(d); fn(r as unknown as ExplorerSchema); })}
                        onRules={(fn) => update((d) => { d.outcome_rules ??= []; fn(d.outcome_rules as ExplorerRule[]); })} />
                ) : (
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <p className="text-sm text-ee-muted">Run a test call first. Its full response opens here, and you tick what the customer should see.</p>
                        <Button onClick={onGoToTest}><Play className="size-4" />Go to Test call</Button>
                    </div>
                )}
            </Card>

            <Card title={`Shown to the customer (${schema.fields.length})`} actions={!readOnly && <Button size="sm" variant="secondary" onClick={() => update((d) => { ensure(d).fields.push({ key: `field_${schema.fields.length + 1}`, path: '', label: 'New field', format: 'text', mask: 'none', outcomes: ['verified'] }); })}><Plus className="size-4" />Add by path</Button>}>
                {schema.fields.length === 0 && <p className="text-sm text-ee-muted">Nothing yet. Tick values in the response above.</p>}
                <fieldset disabled={readOnly} className="space-y-2">
                    {schema.fields.map((f, i) => (
                        <details key={i} className="group rounded-ee border border-ee-border bg-ee-bg/40">
                            <summary className="flex cursor-pointer list-none items-center gap-3 px-3 py-2 text-sm">
                                <ChevronRight className="size-4 shrink-0 text-ee-muted transition-transform group-open:rotate-90" />
                                <span className="min-w-0 flex-1 truncate">{f.section && <span className="text-ee-muted">{f.section} · </span>}<span className="font-medium">{f.label}</span> <Mono className="ml-1 text-ee-faint">{f.path}</Mono></span>
                                <span className="shrink-0 text-xs text-ee-muted">{f.format}</span>
                                <span className="flex shrink-0 gap-1" onClick={(e) => e.preventDefault()}>
                                    <Button variant="ghost" size="sm" aria-label="Move up" disabled={i === 0} onClick={() => update((d) => { const a = ensure(d).fields; [a[i - 1], a[i]] = [a[i], a[i - 1]]; })}><ArrowUp className="size-4" /></Button>
                                    <Button variant="ghost" size="sm" aria-label="Move down" disabled={i === schema.fields.length - 1} onClick={() => update((d) => { const a = ensure(d).fields; [a[i + 1], a[i]] = [a[i], a[i + 1]]; })}><ArrowDown className="size-4" /></Button>
                                    <Button variant="ghost" size="sm" aria-label="Remove" onClick={() => update((d) => { ensure(d).fields.splice(i, 1); })}><Trash2 className="size-4 text-ee-rose" /></Button>
                                </span>
                            </summary>
                            <div className="grid gap-3 border-t border-ee-border p-3 md:grid-cols-2 xl:grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)_minmax(0,1fr)_140px]">
                                <Field label="Response path" htmlFor={`rp${i}`}><PathInput id={`rp${i}`} value={f.path} paths={paths} onChange={(v) => update((d) => { ensure(d).fields[i].path = v; })} /></Field>
                                <Field label="Label" htmlFor={`rl${i}`}><Input id={`rl${i}`} value={f.label} onChange={(e) => update((d) => { ensure(d).fields[i].label = e.target.value; })} /></Field>
                                <Field label="Section" htmlFor={`rs${i}`}><Input id={`rs${i}`} value={f.section ?? ''} placeholder="None" onChange={(e) => update((d) => { ensure(d).fields[i].section = e.target.value || undefined; })} /></Field>
                                <Field label="Format" htmlFor={`rf${i}`}><Select id={`rf${i}`} value={f.format} onChange={(e) => update((d) => { ensure(d).fields[i].format = e.target.value; })}>{formats.map((x) => <option key={x}>{x}</option>)}</Select></Field>
                                <div className="flex flex-wrap items-center gap-4 text-xs md:col-span-2 xl:col-span-4">
                                    <span className="text-ee-muted">Show for:</span>
                                    {(['verified', 'no_match'] as const).map((o) => <Checkbox key={o} label={o === 'verified' ? 'Found' : 'Not found'} checked={(f.outcomes ?? []).includes(o)} onChange={(v) => update((d) => { const fx = ensure(d).fields[i]; fx.outcomes = v ? [...(fx.outcomes ?? []), o] : (fx.outcomes ?? []).filter((x) => x !== o); })} />)}
                                    <Checkbox label="Copy button" checked={!!f.copyable} onChange={(v) => update((d) => { ensure(d).fields[i].copyable = v; })} />
                                    <Checkbox label="Only when…" checked={!!f.show_when} onChange={(v) => update((d) => { ensure(d).fields[i].show_when = v ? { path: f.path, op: 'exists' } : null; })} />
                                    {f.show_when && <ConditionRow c={f.show_when} ops={ops} paths={paths} id={`sw${i}`} onChange={(c) => update((d) => { ensure(d).fields[i].show_when = c; })} />}
                                </div>
                            </div>
                        </details>
                    ))}
                </fieldset>
            </Card>

            {tables.length > 0 && (
                <Card title={`Tables (${tables.length})`}>
                    <fieldset disabled={readOnly} className="space-y-3">
                        {tables.map((t, i) => (
                            <div key={t.path} className="grid gap-3 rounded-ee border border-ee-border bg-ee-bg/40 p-3 sm:grid-cols-[minmax(0,1fr)_140px_auto]">
                                <Field label={<>Table title <Mono className="text-ee-faint">{t.path}</Mono></>} htmlFor={`tt${i}`}><Input id={`tt${i}`} value={t.label} onChange={(e) => update((d) => { (ensure(d).repeatables[i] as ExplorerTable).label = e.target.value; })} /></Field>
                                <Field label="Max rows" htmlFor={`tm${i}`}><Input id={`tm${i}`} inputMode="numeric" value={t.max_rows} onChange={(e) => update((d) => { (ensure(d).repeatables[i] as ExplorerTable).max_rows = Math.max(1, Math.min(500, Number(e.target.value) || 50)); })} /></Field>
                                <div className="flex items-end pb-1"><Button variant="ghost" size="sm" aria-label="Remove table" onClick={() => update((d) => { ensure(d).repeatables.splice(i, 1); })}><Trash2 className="size-4 text-ee-rose" /></Button></div>
                                <p className="text-xs text-ee-muted sm:col-span-3">Columns: {t.columns.length ? t.columns.map((c) => c.label).join(', ') : 'none yet'}. Tick values inside the list above to add or remove columns.</p>
                            </div>
                        ))}
                    </fieldset>
                </Card>
            )}

            <Card title="Provider reference & advanced">
                <fieldset disabled={readOnly} className="space-y-4">
                    <Field label="Provider reference path" htmlFor="refp" hint="Shown to support next to the EagleEye reference."><PathInput id="refp" value={schema.reference_path ?? ''} paths={paths} onChange={(v) => update((d) => { ensure(d).reference_path = v; })} /></Field>
                    <details className="text-sm"><summary className="cursor-pointer text-ee-muted">Edit tables as JSON</summary>
                        <div className="mt-3"><Field label="Tables (JSON)" htmlFor="rep" error={repErr ?? undefined} hint={<>Each: <Mono>{'{path, label, max_rows, outcomes, columns:[{path,label,format}]}'}</Mono></>}>
                            <Textarea id="rep" rows={6} className="font-mono text-xs" value={repText} spellCheck={false} onChange={(e) => { setRepText(e.target.value); try { const v = JSON.parse(e.target.value); if (!Array.isArray(v)) throw new Error(); setRepErr(null); update((d) => { ensure(d).repeatables = v; }); } catch { setRepErr('Must be a JSON array.'); } }} />
                        </Field></div>
                    </details>
                </fieldset>
            </Card>
        </div>
    );
}

function ConditionRow({ c, ops, paths, onChange, id }: { c: Condition; ops: string[]; paths: string[]; onChange: (c: Condition) => void; id: string }) {
    const needsValue = !['exists', 'missing', 'truthy', 'falsy'].includes(c.op);
    return (
        <div className="flex flex-1 flex-wrap items-center gap-2">
            <div className="min-w-48 flex-1"><PathInput id={id} value={c.path} paths={paths} onChange={(v) => onChange({ ...c, path: v })} /></div>
            <Select className="w-32" value={c.op} onChange={(e) => onChange({ ...c, op: e.target.value })} aria-label="Operator">{ops.map((o) => <option key={o}>{o}</option>)}</Select>
            {needsValue && <Input className="w-40 font-mono text-xs" aria-label="Value" placeholder={['in', 'not_in'].includes(c.op) ? 'a, b, c' : 'value'} value={Array.isArray(c.value) ? c.value.join(', ') : (c.value ?? '')} onChange={(e) => onChange({ ...c, value: ['in', 'not_in'].includes(c.op) ? e.target.value.split(',').map((s) => s.trim()).filter(Boolean) : e.target.value })} />}
        </div>
    );
}

/* ───────────── Step 6: outcome rules ───────────── */
function OutcomeStep({ draft, readOnly, paths, ops, update }: { draft: Version; readOnly: boolean; paths: string[]; ops: string[]; update: (fn: (d: Version) => void) => void }) {
    const rules = draft.outcome_rules ?? [];
    return (
        <Card title="Outcome rules" actions={!readOnly && <Button size="sm" onClick={() => update((d) => { d.outcome_rules = [...(d.outcome_rules ?? []), { outcome: 'verified', match: 'all', conditions: [{ path: '$.status', op: 'equals', value: 'success' }] }]; })}><Plus className="size-4" />Add rule</Button>}>
            <Alert tone="cyan" title="How billing follows these rules">
                Rules are checked top to bottom on <b>HTTP 200</b> responses only. The first match wins. <b>Found</b> and <b>Not found</b> are charged. <b>Failed</b> releases the reserved amount. A 200 that matches no rule counts as an unrecognised response and is not charged. Non-200 responses, timeouts and invalid JSON are always failures.
            </Alert>
            <fieldset disabled={readOnly} className="mt-4 space-y-3">
                {rules.map((r, i) => (
                    <div key={i} className="rounded-ee border border-ee-border bg-ee-bg/40 p-3">
                        <div className="mb-2 flex flex-wrap items-center gap-2 text-sm">
                            <span className="text-ee-muted">#{i + 1} Result is</span>
                            <Select className="w-36" value={r.outcome} onChange={(e) => update((d) => { d.outcome_rules![i].outcome = e.target.value as any; })} aria-label="Outcome"><option value="verified">Found</option><option value="no_match">Not found</option><option value="failed">Failed</option></Select>
                            <span className="text-ee-muted">when</span>
                            <Select className="w-24" value={r.match} onChange={(e) => update((d) => { d.outcome_rules![i].match = e.target.value as any; })} aria-label="Match"><option value="all">all</option><option value="any">any</option></Select>
                            <span className="text-ee-muted">of these match</span>
                            <span className="ml-auto flex gap-1">
                                <Button variant="ghost" size="sm" aria-label="Move up" disabled={i === 0} onClick={() => update((d) => { const a = d.outcome_rules!; [a[i - 1], a[i]] = [a[i], a[i - 1]]; })}><ArrowUp className="size-4" /></Button>
                                <Button variant="ghost" size="sm" aria-label="Remove rule" onClick={() => update((d) => { d.outcome_rules!.splice(i, 1); })}><Trash2 className="size-4 text-ee-rose" /></Button>
                            </span>
                        </div>
                        <div className="space-y-2">
                            {r.conditions.map((c, j) => (
                                <div key={j} className="flex items-center gap-2">
                                    <ConditionRow c={c} ops={ops} paths={paths} id={`c${i}_${j}`} onChange={(nc) => update((d) => { d.outcome_rules![i].conditions[j] = nc; })} />
                                    <Button variant="ghost" size="sm" aria-label="Remove condition" onClick={() => update((d) => { d.outcome_rules![i].conditions.splice(j, 1); })}><Trash2 className="size-4" /></Button>
                                </div>
                            ))}
                            <Button variant="ghost" size="sm" onClick={() => update((d) => { d.outcome_rules![i].conditions.push({ path: '', op: 'equals', value: '' }); })}><Plus className="size-3.5" />Condition</Button>
                        </div>
                    </div>
                ))}
            </fieldset>
        </Card>
    );
}

/* ───────────── Step 7: test ───────────── */
function JsonBlock({ title, value, defaultOpen = false }: { title: ReactNode; value: Json; defaultOpen?: boolean }) {
    const [open, setOpen] = useState(defaultOpen);
    return (
        <div className="rounded-ee border border-ee-border">
            <button className="flex w-full items-center gap-2 px-3 py-2 text-left text-sm" onClick={() => setOpen(!open)} aria-expanded={open}>{open ? <ChevronDown className="size-4" /> : <ChevronRight className="size-4" />}{title}</button>
            {open && <pre className="max-h-96 overflow-auto border-t border-ee-border bg-ee-bg p-3 font-mono text-xs">{typeof value === 'string' ? value : JSON.stringify(value, null, 2)}</pre>}
        </div>
    );
}

function TestStep({ draft, update, readOnly, defaultEnv, beforeRun, onPaths, onResponse, onNext }: { draft: Version; update: (fn: (d: Version) => void) => void; readOnly: boolean; defaultEnv: string; beforeRun: () => Promise<boolean>; onPaths: (p: string[]) => void; onResponse: (entry: { status: number; body: Json; saved_at: string; source?: string }, saveAs: string | null) => void; onNext: () => void }) {
    const [env, setEnv] = useState(defaultEnv === 'production' ? 'test' : defaultEnv);
    const [mode, setMode] = useState<'live' | 'paste'>('live');
    const [inputs, setInputs] = useState<Record<string, unknown>>({});
    const [paste, setPaste] = useState('{\n  "status": "success",\n  "data": {}\n}');
    const [pasteStatus, setPasteStatus] = useState('200');
    const [saveAs, setSaveAs] = useState('');
    const [busy, setBusy] = useState(false);
    const [res, setRes] = useState<TestResult | null>(null);
    const [err, setErr] = useState<string | null>(null);
    const fields = (draft.form_schema?.fields ?? []) as FormField[];
    const [replaced, setReplaced] = useState(false);
    const rules = (draft.outcome_rules ?? []) as ExplorerRule[];
    const fix = res?.evaluation?.failure_code === 'unrecognized_response' && rules.length > 0 && res.response?.body && typeof res.response.body === 'object' ? suggest(res.response.body) : null;
    const fixRules = fix ? suggestedRules(fix) : [];

    const run = async () => {
        setReplaced(false);
        setErr(null);
        if (!(await beforeRun())) return;
        let sample = null;
        if (mode === 'paste') {
            // JSON is parsed here; XML (or anything else) goes as text and the server reads it.
            try { sample = { status: Number(pasteStatus), body: JSON.parse(paste) }; } catch {
                if (!paste.trim().startsWith('<')) { setErr('The pasted response is neither valid JSON nor XML.'); return; }
                sample = { status: Number(pasteStatus), body: paste };
            }
        }
        setBusy(true);
        try {
            const { data } = await adminApi.post(`/admin/api-builder/versions/${draft.id}/test`, { inputs, sample_response: sample, environment: env, save_as: saveAs || null });
            setRes(data);
            if (data.paths) onPaths(data.paths);
            if (data.ok && data.response?.body && typeof data.response.body === 'object') onResponse({ status: data.response.status, body: data.response.body, saved_at: new Date().toISOString(), source: data.source }, saveAs || null);
        } catch (e: any) { setErr(e?.response?.status === 403 ? 'You need credential access to test against production.' : apiError(e).message); } finally { setBusy(false); }
    };
    const inputErrors = Object.fromEntries(Object.entries(res?.input_errors ?? {}).map(([k, v]) => [k, Array.isArray(v) ? v[0] : v]));

    return (
        <div className="space-y-6">
            <Card title="Run a test">
                <div className="grid gap-4 sm:grid-cols-3">
                    <Field label="Source" htmlFor="src"><Select id="src" value={mode} onChange={(e) => setMode(e.target.value as any)}><option value="live">Call the provider</option><option value="paste">Paste a sample response</option></Select></Field>
                    {mode === 'live' && <Field label="Environment" htmlFor="tenv"><Select id="tenv" value={env} onChange={(e) => setEnv(e.target.value)}><option value="mock">Mock fixtures</option><option value="test">Test credentials</option><option value="production">Production credentials</option></Select></Field>}
                    <Field label="Save response as sample" htmlFor="sa" hint="API keys and tokens are hidden before saving."><Select id="sa" value={saveAs} onChange={(e) => setSaveAs(e.target.value)}><option value="">Don't save</option><option value="success">Found sample</option><option value="no_match">Not found sample</option><option value="failure">Failure sample</option></Select></Field>
                </div>
                {env === 'production' && mode === 'live' && <div className="mt-3"><Alert tone="amber">This calls the real provider with production credentials and may cost money. Tests never touch a customer wallet.</Alert></div>}
                {mode === 'live' && env === 'mock' && <p className="mt-3 text-xs text-ee-muted">Mock tokens: values containing <Mono>NOMAT</Mono>/<Mono>00000000</Mono> → no match · <Mono>ERROR</Mono>/<Mono>99999200</Mono> → 200 provider error · <Mono>FAILS</Mono>/<Mono>99999500</Mono> → HTTP 500 · <Mono>TIMEO</Mono>/<Mono>99999408</Mono> → timeout · <Mono>BADJS</Mono>/<Mono>99999999</Mono> → invalid JSON.</p>}
                <div className="mt-5">
                    {mode === 'live' ? (
                        fields.length ? <DynamicForm fields={fields} values={inputs} errors={inputErrors} onChange={(k, v) => setInputs((s) => ({ ...s, [k]: v }))} /> : <p className="text-sm text-ee-muted">Add form fields first.</p>
                    ) : (
                        <div className="grid gap-4 sm:grid-cols-[120px_minmax(0,1fr)]">
                            <Field label="HTTP status" htmlFor="ps"><Input id="ps" inputMode="numeric" value={pasteStatus} onChange={(e) => setPasteStatus(e.target.value)} /></Field>
                            <Field label="Response body (JSON or XML)" htmlFor="pb"><Textarea id="pb" rows={10} className="font-mono text-xs" spellCheck={false} value={paste} onChange={(e) => setPaste(e.target.value)} /></Field>
                        </div>
                    )}
                </div>
                {err && <div className="mt-3"><Alert tone="rose">{err}</Alert></div>}
                <div className="mt-4 flex justify-end gap-2">
                    {res?.ok && res.response?.body && typeof res.response.body === 'object' && <Button variant="secondary" onClick={onNext}>Choose what to show<ChevronRight className="size-4" /></Button>}
                    <Button onClick={run} loading={busy}><Play className="size-4" />Run test</Button>
                </div>
            </Card>

            {res && (
                <Card title="Test result">
                    {!res.ok && <Alert tone="rose" title="Inputs failed validation">Fix the highlighted fields. Nothing was sent to the provider.</Alert>}
                    {res.evaluation && !(draft.outcome_rules ?? []).length && res.response && res.response.status >= 200 && res.response.status < 300 && typeof res.response.body === 'object' ? (
                        // No rules yet: a 2xx JSON response is a success for setup purposes, not a "failed" check.
                        <div className="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-ee border border-ee-green/40 bg-ee-green/10 p-4">
                            <div className="flex items-center gap-3">
                                <CheckCircle2 className="size-6 shrink-0 text-ee-green" />
                                <div>
                                    <p className="font-display font-semibold text-ee-green">Response received</p>
                                    <p className="text-sm text-ee-muted">HTTP {res.response.status}{res.source !== 'sample' && res.response.duration_ms ? ` in ${res.response.duration_ms} ms` : ''}. Next, pick what customers see. EagleEye suggests it for you.</p>
                                </div>
                            </div>
                            <Button onClick={onNext}>Choose what to show<ChevronRight className="size-4" /></Button>
                        </div>
                    ) : res.evaluation && (
                        <div className="mb-4 grid gap-3 sm:grid-cols-4">
                            <Info label="HTTP status" value={res.response?.transport_error ? res.response.transport_error : String(res.response?.status)} />
                            <Info label="Outcome" value={({ verified: 'Found', no_match: 'Not found', failed: 'Failed' } as Record<string, string>)[res.evaluation.outcome] ?? res.evaluation.outcome} />
                            <Info label="Would charge" value={res.evaluation.chargeable ? 'Yes' : 'No, nothing charged'} />
                            <Info label="Time" value={res.source !== 'sample' && res.response?.duration_ms != null ? `${res.response.duration_ms} ms` : '—'} />
                        </div>
                    )}
                    {fixRules.length > 0 && !readOnly && (
                        <div className="mb-4 rounded-ee border border-ee-amber/40 bg-ee-amber/10 p-4">
                            <p className="font-display font-semibold text-ee-amber">{replaced ? 'Rules replaced. Run the test again to confirm.' : 'Your outcome rules don\'t fit this response'}</p>
                            {!replaced && <>
                                <ul className="mt-2 space-y-1 text-sm">
                                    <li><span className="text-ee-muted">You have:</span> {rules.map((r) => `${r.outcome === 'verified' ? 'Found' : r.outcome === 'no_match' ? 'Not found' : 'Failed'} when ${ruleText(r)}`).join('; ')}</li>
                                    <li><span className="text-ee-muted">Suggested:</span> {fixRules.map((r) => `${r.outcome === 'verified' ? 'Found' : 'Not found'} when ${ruleText(r)}`).join('; ')}</li>
                                </ul>
                                <div className="mt-3 flex flex-wrap gap-2">
                                    <Button onClick={() => { update((d) => { d.outcome_rules = fixRules as Rule[]; }); setReplaced(true); }}><Wand2 className="size-4" />Use suggested rules</Button>
                                </div>
                            </>}
                        </div>
                    )}
                    {res.evaluation?.diagnostic != null && (draft.outcome_rules ?? []).length > 0 && !(fixRules.length > 0 && !readOnly) && <p className="mb-4 text-sm text-ee-muted">{res.evaluation.failure_code && <Mono>{res.evaluation.failure_code}</Mono>} {diagnosticText(res.evaluation.diagnostic)}.{res.evaluation.failure_code === 'unrecognized_response' && ' None of your outcome rules matched this response. Adjust them in Outcome rules.'}{res.evaluation.matched_rule != null && ` (rule #${res.evaluation.matched_rule + 1})`}</p>}
                    {res.result_preview && (res.result_preview.fields.length > 0 || res.result_preview.rows.length > 0) && <div className="mb-4"><ResultFields fields={res.result_preview.fields} rows={res.result_preview.rows} /></div>}
                    <div className="space-y-2">
                        <JsonBlock title={<>Request sent <span className="text-ee-faint">(keys hidden)</span></>} value={res.request_preview} />
                        {res.response && <JsonBlock title={<>Response body <span className="text-ee-faint">(keys hidden)</span></>} value={res.response.body} defaultOpen={JSON.stringify(res.response.body ?? '').length < 6000} />}
                    </div>
                </Card>
            )}
        </div>
    );
}
/* ───────────── Setup file: import / export everything but secrets ───────────── */
const SETUP_EXAMPLE = `{
  "price_rupees": 5,
  "response_schema": {
    "fields": [
      { "path": "$.data.name", "label": "Name" },
      { "path": "$.data.pan_number | $.result.pan", "label": "PAN", "format": "uppercase" }
    ]
  },
  "outcome_rules": [
    { "outcome": "verified", "conditions": [{ "path": "$.status", "op": "equals", "value": true }, { "path": "$.data.pan_number", "op": "exists" }] },
    { "outcome": "no_match", "conditions": [{ "path": "$.status", "op": "equals", "value": true }, { "path": "$.data.pan_number", "op": "missing" }] }
  ]
}`;

function SetupFileModal({ open, onClose, draft, readOnly, dirty, save, onImported }: { open: boolean; onClose: () => void; draft: Version; readOnly: boolean; dirty: boolean; save: () => Promise<boolean>; onImported: (v: Version, problems: string[]) => void }) {
    const [text, setText] = useState('');
    const [busy, setBusy] = useState(false);
    const [errs, setErrs] = useState<string[]>([]);
    const [done, setDone] = useState<{ applied: string[]; warnings: string[]; problems: string[] } | null>(null);
    const fileRef = useRef<HTMLInputElement>(null);
    const labels: Record<string, string> = { request_config: 'Request', form_schema: 'Form', response_schema: 'What to show', outcome_rules: 'Outcome rules', consent: 'Consent', price_rupees: 'Price' };

    const download = async () => {
        if (dirty && !(await save())) return;
        window.location.href = `/admin/api-builder/versions/${draft.id}/setup`;
    };
    const submit = async () => {
        setErrs([]); setDone(null);
        let setup: Json;
        try { setup = JSON.parse(text); } catch { setErrs(['This is not valid JSON.']); return; }
        if (!setup || typeof setup !== 'object' || Array.isArray(setup)) { setErrs(['The file must be a JSON object.']); return; }
        if (dirty && !(await save())) return;
        setBusy(true);
        try {
            const { data } = await adminApi.post(`/admin/api-builder/versions/${draft.id}/setup`, { setup });
            setDone({ applied: data.applied, warnings: data.warnings, problems: data.problems });
            onImported(data.version, data.problems);
        } catch (e) {
            const err = apiError(e);
            setErrs(err.details?.problems ?? [err.message]);
        } finally { setBusy(false); }
    };

    return (
        <Modal open={open} onClose={onClose} title="Setup file" footer={<><Button variant="ghost" onClick={onClose}>Close</Button>{!readOnly && <Button loading={busy} disabled={!text.trim()} onClick={submit}><Upload className="size-4" />Import</Button>}</>}>
            <div className="space-y-4 text-sm">
                <p className="text-ee-muted">A setup file holds this check's request, form, what to show, outcome rules and price as JSON. Sections you include replace the draft's; sections you leave out stay as they are. Secrets never go in it: they stay in the credential as <Mono>{'{{credential.name}}'}</Mono>.</p>
                <div className="flex flex-wrap gap-2">
                    <Button variant="secondary" size="sm" onClick={download}><Download className="size-4" />Download this setup</Button>
                    {!readOnly && <Button variant="secondary" size="sm" onClick={() => fileRef.current?.click()}><Upload className="size-4" />Choose a .json file</Button>}
                    {!readOnly && <Button variant="ghost" size="sm" onClick={() => setText(SETUP_EXAMPLE)}>Insert example</Button>}
                    <input ref={fileRef} type="file" accept="application/json,.json" className="hidden" onChange={async (e) => { const f = e.target.files?.[0]; if (f) setText(await f.text()); e.target.value = ''; }} />
                </div>
                {readOnly ? <Alert tone="cyan">Create a draft to import a setup file.</Alert> : (
                    <Field label="Setup JSON" htmlFor="setup-json"><Textarea id="setup-json" rows={12} className="font-mono text-xs" spellCheck={false} value={text} onChange={(e) => setText(e.target.value)} placeholder='{ "response_schema": { … }, "outcome_rules": [ … ] }' /></Field>
                )}
                {errs.length > 0 && <Alert tone="rose" title="Nothing was changed"><ul className="list-disc pl-5">{errs.map((x, i) => <li key={i}>{x}</li>)}</ul></Alert>}
                {done && (
                    <Alert tone="green" title={`Imported: ${done.applied.map((a) => labels[a] ?? a).join(', ')}`}>
                        {done.problems.length > 0 ? <>Still to do before publishing:<ul className="list-disc pl-5">{done.problems.map((x, i) => <li key={i}>{x}</li>)}</ul></> : 'Ready to test and publish.'}
                    </Alert>
                )}
            </div>
        </Modal>
    );
}

const Info = ({ label, value }: { label: string; value: string }) => <div className="rounded-ee border border-ee-border bg-ee-bg/60 p-3"><p className="text-xs text-ee-muted">{label}</p><p className="font-display font-medium">{value}</p></div>;

/* ───────────── Step 8: publish & versions ───────────── */
function PublishStep({ check, draft, problems, versions, dirty, save }: { check: Props['check']; draft: Version | null; problems: string[]; versions: Props['versions']; dirty: boolean; save: () => Promise<boolean> }) {
    const [confirm, setConfirm] = useState(false);
    const [rollback, setRollback] = useState<Props['versions'][number] | null>(null);
    const [busy, setBusy] = useState(false);
    const isDraft = draft?.status === 'draft';
    const hasSuccessSample = !!draft?.sample_responses?.success;
    return (
        <div className="space-y-6">
            {isDraft && (
                <Card title={`Publish version ${draft!.version}`}>
                    {problems.length > 0 ? (
                        <Alert tone="rose" title="Fix these before publishing"><ul className="list-disc pl-5">{problems.map((p, i) => <li key={i}>{p}</li>)}</ul></Alert>
                    ) : (
                        <Alert tone="green" title="Ready to publish">Publishing makes this version live for customers immediately. Runs already in progress keep the version they started with.</Alert>
                    )}
                    {!hasSuccessSample && <p className="mt-3 flex items-center gap-1 text-sm text-ee-amber"><AlertTriangle className="size-4" />No successful test response is saved yet. Run a test and save it as the Found sample.</p>}
                    <div className="mt-4 flex justify-end"><Button disabled={problems.length > 0} onClick={async () => { if (dirty && !(await save())) return; setConfirm(true); }}><Rocket className="size-4" />Publish</Button></div>
                </Card>
            )}
            {!check.enabled && <Alert tone="amber">This check is disabled. Users will not see it until you enable it under Details.</Alert>}
            <Card title="Versions">
                <Table head={['Version', 'Status', 'Published', 'Price at publish', 'Runs', '']}>
                    {versions.map((v) => (
                        <tr key={v.id}>
                            <Td>v{v.version}</Td>
                            <Td><Badge tone={v.status === 'published' ? 'green' : v.status === 'draft' ? 'amber' : 'neutral'}>{v.status}</Badge>{v.id === check.published_version_id && <span className="ml-2 text-xs text-ee-cyan">Live</span>}</Td>
                            <Td className="text-xs">{v.published_at ? <>{formatDate(v.published_at)}<span className="block text-ee-muted">{v.published_by}</span></> : '—'}</Td>
                            <Td>{v.price ?? '—'}</Td>
                            <Td>{v.requests}</Td>
                            <Td>{v.published_at && v.id !== check.published_version_id && <Button size="sm" variant="ghost" onClick={() => setRollback(v)}><History className="size-3.5" />Roll back</Button>}</Td>
                        </tr>
                    ))}
                </Table>
            </Card>
            <Modal open={confirm} onClose={() => setConfirm(false)} title={`Publish ${check.name} v${draft?.version}?`} footer={<><Button variant="ghost" onClick={() => setConfirm(false)}>Cancel</Button><Button loading={busy} onClick={() => { setBusy(true); router.post(`/admin/api-builder/versions/${draft!.id}/publish`, {}, { onFinish: () => { setBusy(false); setConfirm(false); } }); }}><CheckCircle2 className="size-4" />Publish now</Button></>}>
                <p className="text-sm">Customers see the new form and result layout the next time they open the check. This is recorded in the audit log.</p>
            </Modal>
            <Modal open={!!rollback} onClose={() => setRollback(null)} title={`Roll back to v${rollback?.version}?`} footer={<><Button variant="ghost" onClick={() => setRollback(null)}>Cancel</Button><Button variant="danger" loading={busy} onClick={() => { setBusy(true); router.post(`/admin/api-builder/${check.id}/rollback/${rollback!.id}`, {}, { onFinish: () => { setBusy(false); setRollback(null); } }); }}>Roll back</Button></>}>
                <p className="text-sm">Version {rollback?.version} becomes live again. The current version is kept in history.</p>
            </Modal>
        </div>
    );
}

/* ───────────── Live mobile preview ───────────── */
function LivePreview({ check, draft }: { check: Props['check']; draft: Version | null }) {
    const [tab, setTab] = useState<'form' | 'result'>('form');
    const [sample, setSample] = useState<'latest' | 'success' | 'no_match' | 'failure'>(draft?.sample_responses?.latest ? 'latest' : 'success');
    const [values, setValues] = useState<Record<string, unknown>>({});
    const [preview, setPreview] = useState<{ fields: ResultField[]; rows: ResultSection[]; outcome: string | null; missing_sample?: boolean; rules_missing?: boolean } | null>(null);
    const timer = useRef<number | undefined>(undefined);
    const latestAt = draft?.sample_responses?.latest?.saved_at;
    const schemaKey = useMemo(() => JSON.stringify([draft?.response_schema, draft?.outcome_rules, sample, latestAt]), [draft?.response_schema, draft?.outcome_rules, sample, latestAt]);
    useEffect(() => {
        if (tab !== 'result' || !draft) return;
        window.clearTimeout(timer.current);
        timer.current = window.setTimeout(async () => {
            try { const { data } = await adminApi.post(`/admin/api-builder/versions/${draft.id}/preview`, { response_schema: draft.response_schema ?? { fields: [], repeatables: [] }, outcome_rules: draft.outcome_rules ?? [], sample }); setPreview(data); } catch { setPreview(null); }
        }, 400);
    }, [schemaKey, tab, draft?.id]);

    const fields = (draft?.form_schema?.fields ?? []) as FormField[];
    const price = `₹${(check.default_price_paise / 100).toLocaleString('en-IN', { minimumFractionDigits: check.default_price_paise % 100 ? 2 : 0 })}`;
    return (
        <div className="space-y-3">
            <Tabs value={tab} onChange={setTab} tabs={[{ value: 'form', label: 'Form Preview' }, { value: 'result', label: 'Result Preview' }]} />
            {tab === 'result' && <Select value={sample} onChange={(e) => setSample(e.target.value as any)} aria-label="Sample"><option value="latest">Latest test response</option><option value="success">Found sample</option><option value="no_match">Not found sample</option><option value="failure">Failure sample</option></Select>}
            <MobileFrame title={check.name}>
                {tab === 'form' ? (
                    <div className="space-y-3">
                        <div className="flex items-center gap-2"><span className="grid size-8 place-items-center rounded-ee border border-ee-border text-ee-cyan"><CheckIcon name={check.icon} className="size-4" /></span><p className="text-xs text-ee-muted">{check.description}</p></div>
                        <DynamicForm compact fields={fields} values={values} errors={{}} onChange={(k, v) => setValues((s) => ({ ...s, [k]: v }))} />
                        {draft?.consent?.purpose_required && <Field label="Purpose" htmlFor="pv-purpose"><Input id="pv-purpose" placeholder="Why are you running this check?" /></Field>}
                        {draft?.consent?.required && <label className="flex gap-2 text-xs text-ee-muted"><input type="checkbox" className="mt-0.5 accent-[var(--color-ee-cyan)]" />{draft.consent.text || 'Consent text'}</label>}
                        <div className="rounded-ee border border-ee-border bg-ee-surface p-2 text-xs"><span className="text-ee-muted">Price</span> <span className="float-right font-display">{price}</span></div>
                        <button type="button" className="w-full rounded-ee bg-ee-cyan py-2.5 font-display text-sm font-semibold text-ee-ink">Run check for {price}</button>
                    </div>
                ) : preview?.missing_sample ? (
                    <p className="text-xs text-ee-muted">{sample === 'latest' ? 'No test response yet. Run a test call first.' : `No ${sample.replace('_', ' ')} sample saved yet. Run a test and save its response as a sample.`}</p>
                ) : preview ? (
                    <div className="space-y-3">
                        {preview.rules_missing && <p className="rounded-ee border border-ee-amber/40 bg-ee-amber/10 p-2 text-[11px] text-ee-amber">Previewed as Found. Add outcome rules before publishing.</p>}
                        <OutcomeHeader outcome={(preview.outcome ?? 'failed') as any} title={check.name} />
                        {preview.outcome === 'failed' ? <p className="text-xs text-ee-muted">The check could not be completed. Your wallet was not charged.</p> : <ResultFields compact fields={preview.fields} rows={preview.rows} />}
                        <p className="text-[11px] text-ee-faint">Reference <span className="font-mono">EE-XXXXXXXX</span></p>
                    </div>
                ) : <p className="text-xs text-ee-muted">Loading preview…</p>}
            </MobileFrame>
        </div>
    );
}
