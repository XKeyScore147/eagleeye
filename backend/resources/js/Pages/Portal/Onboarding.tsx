import { router } from '@inertiajs/react';
import { BadgeCheck, Camera, Check, CheckCircle2, Circle, Clock, FileImage, Loader2, Mail, Phone, Trash2, XCircle } from 'lucide-react';
import { ReactNode, useEffect, useRef, useState } from 'react';
import PortalLayout from '@/Layouts/PortalLayout';
import { Alert, Badge, Button, Card, Field, Input, Textarea, cx } from '@/Components/ui';
import { api, apiError } from '@/lib/api';
import { formatDate } from '@/lib/format';

type Requirement = { key: string; label: string; done: boolean; requested: boolean };
type Doc = { id: number; side: string; name: string; size_bytes: number };
type Application = {
    status: string; status_label: string; editable: boolean; reviewer_message: string | null; requested_fields: string[];
    next_action: { type: string; label: string } | null;
    details: { id_type: { code: string; name: string } | null; intended_use: string | null; documents: Doc[] };
    requirements: Requirement[];
    timeline: { key: string; label: string; at: string | null; state: string; message?: string | null }[];
};
type Channel = 'email' | 'sms';
type Contacts = Record<Channel, { verified: boolean; destination: string; code_sent: boolean; resend_after_seconds: number }>;
type IdType = { code: string; name: string; document_requirement: string };
type Props = { application: Application; contacts: Contacts; id_types: IdType[]; otp: { length: number }; documents: { max_kb: number } };

const STEPS = ['Verify email & mobile', 'ID proof', 'Review & submit'];

export default function Onboarding(props: Props) {
    const [app, setApp] = useState(props.application);
    const [contacts, setContacts] = useState(props.contacts);
    const firstOpen = () => {
        const need = (k: string) => app.requirements.find((r) => r.key === k && !r.done);
        if (need('email') || need('mobile')) return 0;
        if (need('id_type') || need('document')) return 1;
        return 2;
    };
    const [step, setStep] = useState(firstOpen);
    const refresh = async () => {
        const [a, c] = await Promise.all([api.get('/me/application'), api.get('/auth/otp/status')]);
        setApp(a.data); setContacts(c.data);
        return a.data as Application;
    };
    const go = (n: number) => { setStep(n); window.scrollTo({ top: 0, behavior: 'smooth' }); };

    if (!['incomplete', 'more_info_required'].includes(app.status)) return <StatusView app={app} />;

    return (
        <PortalLayout title="Finish signing up">
            <div className="mx-auto max-w-2xl">
                <h1 className="font-display text-2xl font-semibold">Finish signing up</h1>
                <p className="mt-1 text-sm text-ee-muted">Step {step + 2} of 4 · {STEPS[step]}</p>
                <ol className="mt-4 grid grid-cols-4 gap-2" aria-label="Progress">
                    {['Account', ...STEPS].map((label, i) => {
                        const done = i === 0 || i - 1 < step;
                        const current = i - 1 === step;
                        return (
                            <li key={label}>
                                <button type="button" disabled={i === 0} onClick={() => go(i - 1)} className="w-full text-left" aria-current={current ? 'step' : undefined}>
                                    <span className={cx('block h-1.5 rounded-full', done ? 'bg-ee-cyan' : current ? 'bg-ee-cyan/50' : 'bg-ee-border')} />
                                    <span className={cx('mt-1.5 hidden text-xs sm:block', current ? 'text-ee-text' : 'text-ee-muted')}>{label}</span>
                                </button>
                            </li>
                        );
                    })}
                </ol>
                {app.status === 'more_info_required' && (
                    <div className="mt-5"><Alert tone="amber" title="More information required">{app.reviewer_message ?? 'Our team needs a few changes before approving your account.'}</Alert></div>
                )}
                <div className="mt-6">
                    {step === 0 && <ContactsStep contacts={contacts} codeLength={props.otp.length} onChanged={refresh} onDone={() => go(1)} />}
                    {step === 1 && <IdStep app={app} types={props.id_types} maxKb={props.documents.max_kb} onChanged={refresh} onDone={() => go(2)} />}
                    {step === 2 && <ReviewStep app={app} onEdit={go} onChanged={refresh} />}
                </div>
            </div>
        </PortalLayout>
    );
}

/* ───────── Step 2: verify email and mobile ───────── */
function ContactsStep({ contacts, codeLength, onChanged, onDone }: { contacts: Contacts; codeLength: number; onChanged: () => Promise<unknown>; onDone: () => void }) {
    const both = contacts.email.verified && contacts.sms.verified;
    return (
        <div className="space-y-4">
            <p className="text-sm text-ee-muted">Verify your email and mobile separately. Each gets its own code.</p>
            <ContactCard channel="email" state={contacts.email} codeLength={codeLength} onChanged={onChanged} />
            <ContactCard channel="sms" state={contacts.sms} codeLength={codeLength} onChanged={onChanged} />
            <Button size="lg" className="w-full" disabled={!both} onClick={onDone}>Continue</Button>
            {!both && <p className="text-center text-xs text-ee-muted">Verify both to continue.</p>}
        </div>
    );
}

function ContactCard({ channel, state, codeLength, onChanged }: { channel: Channel; state: Contacts[Channel]; codeLength: number; onChanged: () => Promise<unknown> }) {
    const isEmail = channel === 'email';
    const [code, setCode] = useState('');
    const [busy, setBusy] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [sent, setSent] = useState(state.code_sent);
    const [wait, setWait] = useState(state.resend_after_seconds);
    const [changing, setChanging] = useState(false);
    const [dest, setDest] = useState('');
    useEffect(() => {
        if (wait <= 0) return;
        const t = setTimeout(() => setWait(wait - 1), 1000);
        return () => clearTimeout(t);
    }, [wait]);

    const run = async (key: string, fn: () => Promise<unknown>) => {
        setBusy(key); setError(null);
        try { await fn(); } catch (e) { const x = apiError(e); setError(x.fields.code ?? x.fields.destination ?? x.message); if (x.details?.retry_after_seconds) setWait(x.details.retry_after_seconds); } finally { setBusy(null); }
    };
    const send = () => run('send', async () => {
        const r = await api.post('/auth/otp/send', { channel });
        setSent(true); setWait(r.data?.resend_after_seconds ?? 30);
    });
    const verify = () => run('verify', async () => { await api.post('/auth/otp/verify', { channel, code }); await onChanged(); });
    const change = () => run('change', async () => {
        await api.post('/me/contact-change', { channel, destination: dest.trim() });
        setChanging(false); setSent(true); setCode(''); setWait(30); await onChanged();
    });
    const Icon = isEmail ? Mail : Phone;

    return (
        <Card>
            <div className="flex items-start gap-3">
                <span className="flex size-10 shrink-0 items-center justify-center rounded-full border border-ee-border-strong bg-ee-raised text-ee-cyan"><Icon className="size-5" aria-hidden /></span>
                <div className="min-w-0 flex-1">
                    <div className="flex flex-wrap items-center gap-2">
                        <h2 className="font-display font-semibold">{isEmail ? 'Email' : 'Mobile'}</h2>
                        {state.verified ? <Badge tone="green">Verified</Badge> : <Badge tone="amber">Not verified</Badge>}
                    </div>
                    <p className="mt-0.5 break-all text-sm text-ee-muted">{state.destination}</p>
                </div>
            </div>
            {!state.verified && (
                <div className="mt-4 space-y-3">
                    {error && <Alert tone="rose">{error}</Alert>}
                    {changing ? (
                        <form onSubmit={(e) => { e.preventDefault(); change(); }} className="space-y-3">
                            <Field label={isEmail ? 'New email' : 'New mobile number'} htmlFor={`new-${channel}`}>
                                <Input id={`new-${channel}`} type={isEmail ? 'email' : 'tel'} inputMode={isEmail ? 'email' : 'tel'} autoCapitalize="none" value={dest} onChange={(e) => setDest(e.target.value)} autoFocus />
                            </Field>
                            <div className="flex gap-2"><Button type="submit" loading={busy === 'change'} disabled={!dest.trim()}>Save and send code</Button><Button type="button" variant="ghost" onClick={() => setChanging(false)}>Cancel</Button></div>
                        </form>
                    ) : !sent ? (
                        <div className="flex flex-wrap items-center gap-3">
                            <Button onClick={send} loading={busy === 'send'}>Send code</Button>
                            <button type="button" className="text-sm text-ee-muted hover:text-ee-text" onClick={() => { setDest(''); setChanging(true); }}>Wrong {isEmail ? 'email' : 'number'}? Change it</button>
                        </div>
                    ) : (
                        <form onSubmit={(e) => { e.preventDefault(); verify(); }} className="space-y-3">
                            <Field label={`Code sent to your ${isEmail ? 'email' : 'mobile'}`} htmlFor={`code-${channel}`}>
                                <Input id={`code-${channel}`} className="font-mono tracking-[0.3em]" inputMode="numeric" autoComplete="one-time-code" maxLength={codeLength} value={code} onChange={(e) => setCode(e.target.value.replace(/\D/g, ''))} autoFocus />
                            </Field>
                            <div className="flex flex-wrap items-center gap-3">
                                <Button type="submit" loading={busy === 'verify'} disabled={code.length < codeLength}>Verify</Button>
                                <button type="button" className="text-sm text-ee-cyan hover:underline disabled:text-ee-faint disabled:no-underline" disabled={wait > 0 || busy !== null} onClick={send}>{wait > 0 ? `Resend in ${wait}s` : 'Resend code'}</button>
                                <button type="button" className="text-sm text-ee-muted hover:text-ee-text" onClick={() => { setDest(''); setChanging(true); }}>Change {isEmail ? 'email' : 'number'}</button>
                            </div>
                        </form>
                    )}
                </div>
            )}
        </Card>
    );
}

/* ───────── Step 3: ID proof ───────── */
function IdStep({ app, types, maxKb, onChanged, onDone }: { app: Application; types: IdType[]; maxKb: number; onChanged: () => Promise<unknown>; onDone: () => void }) {
    const [type, setType] = useState(app.details.id_type?.code ?? '');
    const [busy, setBusy] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);
    const front = useRef<HTMLInputElement>(null);
    const back = useRef<HTMLInputElement>(null);
    const docs = app.details.documents;
    const t = types.find((x) => x.code === type);
    const optional = t?.document_requirement !== 'required';
    const requested = app.requested_fields;

    const choose = async (code: string) => {
        setType(code); setError(null); setBusy('type');
        try { await api.patch('/me/application', { id_type: code }); await onChanged(); } catch (e) { setError(apiError(e).message); } finally { setBusy(null); }
    };
    const upload = async (file: File | undefined, side: 'front' | 'back') => {
        if (!file) return;
        if (file.size > maxKb * 1024) { setError(`The file must be ${Math.floor(maxKb / 1024)} MB or smaller.`); return; }
        setBusy(side); setError(null);
        const body = new FormData();
        body.append('document', file); body.append('side', side);
        try { await api.post('/me/application/documents', body); await onChanged(); } catch (e) { const x = apiError(e); setError(x.fields.document ?? x.message); } finally { setBusy(null); if (front.current) front.current.value = ''; if (back.current) back.current.value = ''; }
    };
    const remove = async (d: Doc) => {
        setBusy(`del-${d.id}`);
        try { await api.delete(`/me/application/documents/${d.id}`); await onChanged(); } catch (e) { setError(apiError(e).message); } finally { setBusy(null); }
    };

    return (
        <div className="space-y-5">
            <p className="text-sm text-ee-muted">Choose your ID proof, then upload a clear photo of it. Photos are stored privately and only seen by our review team.</p>
            {error && <Alert tone="rose">{error}</Alert>}
            <fieldset>
                <legend className="mb-2 text-sm font-medium">ID proof{requested.includes('id_type') && <span className="ml-2 text-ee-amber">Requested by our team</span>}</legend>
                <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                    {types.map((x) => (
                        <label key={x.code} className={cx('flex cursor-pointer items-center gap-3 rounded-ee border px-4 py-3 text-sm', type === x.code ? 'border-ee-cyan bg-ee-cyan/10' : 'border-ee-border bg-ee-surface hover:border-ee-border-strong', !app.editable && 'cursor-not-allowed opacity-60')}>
                            <input type="radio" name="id_type" className="accent-[#00E7F0]" checked={type === x.code} disabled={!app.editable || busy !== null} onChange={() => choose(x.code)} />
                            <span className="flex-1">{x.name}</span>
                            {busy === 'type' && type === x.code && <Loader2 className="size-4 animate-spin" aria-hidden />}
                        </label>
                    ))}
                </div>
            </fieldset>

            {t && (
                <Card title={<>Photo of your {t.name}{optional && <span className="font-normal text-ee-muted"> (optional)</span>}</>}>
                    <p className="text-sm text-ee-muted">JPG, PNG, HEIC or PDF, up to {Math.floor(maxKb / 1024)} MB.{requested.includes('document') && <span className="text-ee-amber"> Requested by our team.</span>}</p>
                    {docs.length > 0 && (
                        <ul className="mt-4 space-y-2">
                            {docs.map((d) => (
                                <li key={d.id} className="flex items-center gap-3 rounded-ee border border-ee-border bg-ee-raised px-3 py-2 text-sm">
                                    <FileImage className="size-5 shrink-0 text-ee-cyan" aria-hidden />
                                    <div className="min-w-0 flex-1"><p className="truncate">{d.name}</p><p className="text-xs text-ee-muted">{d.side === 'back' ? 'Back' : 'Front'} · {Math.round(d.size_bytes / 1024)} KB</p></div>
                                    {app.editable && <Button variant="ghost" size="sm" aria-label={`Remove ${d.name}`} loading={busy === `del-${d.id}`} onClick={() => remove(d)}><Trash2 className="size-4 text-ee-rose" /></Button>}
                                </li>
                            ))}
                        </ul>
                    )}
                    {app.editable && (
                        <div className="mt-4 grid grid-cols-1 gap-2 sm:grid-cols-2">
                            <input ref={front} type="file" accept="image/*,application/pdf" className="hidden" onChange={(e) => upload(e.target.files?.[0], 'front')} />
                            <input ref={back} type="file" accept="image/*,application/pdf" className="hidden" onChange={(e) => upload(e.target.files?.[0], 'back')} />
                            <Button variant={docs.length ? 'secondary' : 'primary'} loading={busy === 'front'} onClick={() => front.current?.click()}><Camera className="size-4" />{docs.some((d) => d.side === 'front') ? 'Replace front photo' : 'Take or upload photo'}</Button>
                            <Button variant="secondary" loading={busy === 'back'} onClick={() => back.current?.click()}><Camera className="size-4" />Upload back photo (if any)</Button>
                        </div>
                    )}
                </Card>
            )}
            <Button size="lg" className="w-full" disabled={busy !== null || !t || (!docs.length && !optional)} onClick={onDone}>Continue</Button>
        </div>
    );
}

/* ───────── Step 4: intended use, review and submit ───────── */
function ReviewStep({ app, onEdit, onChanged }: { app: Application; onEdit: (n: number) => void; onChanged: () => Promise<Application> }) {
    const [use, setUse] = useState(app.details.intended_use ?? '');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const stepFor: Record<string, number> = { email: 0, mobile: 0, id_type: 1, id_number: 1, document: 1 };
    const submit = async () => {
        if (use.trim().length < 10) { setError('Describe how you will use EagleEye in at least a sentence.'); return; }
        setBusy(true); setError(null);
        try {
            await api.patch('/me/application', { intended_use: use.trim() });
            await api.post('/me/application/submit');
            router.visit('/onboarding', { preserveState: false });
        } catch (e) { setError(apiError(e).message); await onChanged(); } finally { setBusy(false); }
    };
    return (
        <div className="space-y-5">
            <Field label="How will you use EagleEye?" htmlFor="use" hint="For example: verifying new suppliers and business partners before onboarding">
                <Textarea id="use" rows={4} maxLength={1000} disabled={!app.editable} value={use} onChange={(e) => setUse(e.target.value)} />
            </Field>
            <Card title="Review">
                <ul className="divide-y divide-ee-border">
                    {app.requirements.filter((r) => r.key !== 'intended_use' && r.key !== 'id_number').map((r) => (
                        <li key={r.key} className="flex items-center gap-3 py-2.5 text-sm">
                            {r.done ? <CheckCircle2 className="size-5 shrink-0 text-ee-green" aria-label="Done" /> : <Circle className="size-5 shrink-0 text-ee-amber" aria-label="Not done" />}
                            <span className="flex-1">{r.label}{r.requested && <span className="block text-xs text-ee-amber">Requested by our team</span>}</span>
                            {stepFor[r.key] !== undefined && app.editable && <button type="button" className="text-ee-cyan hover:underline" onClick={() => onEdit(stepFor[r.key])}>{r.done ? 'Edit' : 'Fix'}</button>}
                        </li>
                    ))}
                </ul>
            </Card>
            {error && <Alert tone="rose">{error}</Alert>}
            <Button size="lg" className="w-full" loading={busy} disabled={!app.editable} onClick={submit}>{app.status === 'more_info_required' ? 'Resubmit for review' : 'Submit for approval'}</Button>
            <p className="text-center text-xs text-ee-muted">Our team reviews new accounts, usually within one business day. We will email and text you when there is an update.</p>
        </div>
    );
}

/* ───────── Waiting, not approved or suspended ───────── */
function StatusView({ app }: { app: Application }) {
    const tone = app.status === 'pending_approval' ? 'cyan' : 'rose';
    const icon: Record<string, ReactNode> = { pending_approval: <Clock className="size-8 text-ee-cyan" />, rejected: <XCircle className="size-8 text-ee-rose" />, suspended: <XCircle className="size-8 text-ee-rose" /> };
    return (
        <PortalLayout title="Your application">
            <div className="mx-auto max-w-xl space-y-6">
                <div className="flex flex-col items-center gap-3 text-center">
                    <span className="flex size-16 items-center justify-center rounded-full border border-ee-border-strong bg-ee-raised">{icon[app.status] ?? <BadgeCheck className="size-8 text-ee-cyan" />}</span>
                    <h1 className="font-display text-2xl font-semibold">{app.status === 'pending_approval' ? 'Application received' : app.status_label}</h1>
                    <p className="text-sm text-ee-muted">{app.next_action?.label}</p>
                </div>
                {app.reviewer_message && <Alert tone={tone === 'rose' ? 'rose' : 'cyan'} title="Message from our team">{app.reviewer_message}</Alert>}
                <Card title="Timeline">
                    <ol className="space-y-3">
                        {app.timeline.map((x, i) => (
                            <li key={i} className="flex gap-3 text-sm">
                                {x.state === 'done' ? <Check className="mt-0.5 size-4 shrink-0 text-ee-green" aria-hidden /> : <Loader2 className="mt-0.5 size-4 shrink-0 animate-spin text-ee-cyan" aria-hidden />}
                                <div><p>{x.label}</p>{x.at && <p className="text-xs text-ee-muted">{formatDate(x.at)}</p>}{x.message && <p className="mt-1 text-xs text-ee-muted">{x.message}</p>}</div>
                            </li>
                        ))}
                    </ol>
                </Card>
                {app.status === 'pending_approval' && <Button variant="secondary" className="w-full" onClick={() => router.visit('/onboarding', { preserveState: false })}>Check for updates</Button>}
            </div>
        </PortalLayout>
    );
}
