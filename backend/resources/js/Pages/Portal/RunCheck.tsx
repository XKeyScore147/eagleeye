import { Link, router } from '@inertiajs/react';
import { ArrowLeft, Wallet } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import PortalLayout from '@/Layouts/PortalLayout';
import CheckIcon from '@/Components/CheckIcon';
import DynamicForm, { normalise, validateField } from '@/Components/DynamicForm';
import ResultView from '@/Components/ResultView';
import ScanPanel from '@/Components/ScanPanel';
import { Alert, Button, Checkbox, Field, LinkButton, Modal, Textarea } from '@/Components/ui';
import { api, apiError, newIdempotencyKey } from '@/lib/api';
import { CheckDetail, Run, WalletSummary } from '@/types';

export default function RunCheck({ check: initial, wallet }: { check: CheckDetail; wallet: WalletSummary }) {
    const [check, setCheck] = useState(initial);
    const [values, setValues] = useState<Record<string, unknown>>({});
    const [errors, setErrors] = useState<Record<string, string | undefined>>({});
    const [consent, setConsent] = useState(false);
    const [purpose, setPurpose] = useState('');
    const [stage, setStage] = useState<'form' | 'submitting' | 'waiting' | 'done'>('form');
    const [run, setRun] = useState<Run | null>(null);
    const [banner, setBanner] = useState<{ tone: 'rose' | 'amber'; text: string; recharge?: boolean } | null>(null);
    const [priceChange, setPriceChange] = useState<{ formatted: string; paise: number } | null>(null);
    const keyRef = useRef(newIdempotencyKey('web'));
    const insufficient = wallet.available.paise < check.price.paise;

    // Inputs changed → a new submission (new idempotency key). Retries of the same inputs reuse it.
    const set = (k: string, v: unknown) => {
        setValues((p) => ({ ...p, [k]: v }));
        setErrors((p) => ({ ...p, [k]: undefined }));
        keyRef.current = newIdempotencyKey('web');
    };

    const poll = async (reference: string) => {
        for (let i = 0; i < 40; i++) {
            await new Promise((r) => setTimeout(r, 1500));
            try {
                const { data } = await api.get(`/runs/${reference}`);
                if (data.data.status === 'completed' || data.data.status === 'failed') return data.data as Run;
            } catch { /* keep polling through brief network loss */ }
        }
        return null;
    };

    const submit = async (expectedPrice = check.price.paise) => {
        const errs: Record<string, string> = {};
        check.form.fields.forEach((f) => { const e = validateField(f, values[f.key]); if (e) errs[f.key] = e; });
        if (check.consent?.required && !consent) errs.consent_accepted = 'Accept the consent statement to continue.';
        if (check.purpose_required && purpose.trim().length < 3) errs.purpose = 'Tell us why you are running this check.';
        setErrors(errs);
        if (Object.keys(errs).length) return;

        setBanner(null);
        setStage('submitting');
        const inputs = Object.fromEntries(check.form.fields.map((f) => [f.key, normalise(f, values[f.key])]));
        try {
            const res = await api.post(`/checks/${check.slug}/runs`, { inputs, expected_price_paise: expectedPrice, consent_accepted: consent, purpose: purpose || null }, { headers: { 'Idempotency-Key': keyRef.current } });
            let r: Run | null = res.data.data;
            if (r && r.status !== 'completed' && r.status !== 'failed') {
                setStage('waiting');
                r = await poll(r.reference);
                if (!r) { router.visit(`/runs/${res.data.data.reference}`); return; }
            }
            setRun(r);
            setStage('done');
        } catch (e) {
            const err = apiError(e);
            setStage('form');
            if (err.code === 'price_changed') { setPriceChange(err.details.price); return; }
            if (err.code === 'validation_failed' || err.code === 'consent_required' || err.code === 'purpose_required') { setErrors(err.fields); return; }
            setBanner({ tone: err.code === 'insufficient_balance' ? 'amber' : 'rose', text: err.message, recharge: err.code === 'insufficient_balance' });
        }
    };

    useEffect(() => { if (stage === 'done') window.scrollTo({ top: 0, behavior: 'smooth' }); }, [stage]);

    return (
        <PortalLayout title={check.name}>
            <Link href="/checks" className="mb-4 inline-flex items-center gap-1 text-sm text-ee-muted hover:text-ee-cyan"><ArrowLeft className="size-4" />All checks</Link>
            <div className="grid grid-cols-1 gap-6 lg:grid-cols-[minmax(0,1fr)_320px]">
                <div className="space-y-5">
                    <header className="flex items-start gap-4">
                        <span className="flex size-12 shrink-0 items-center justify-center rounded-ee border border-ee-cyan/30 bg-ee-cyan/10 text-ee-cyan"><CheckIcon name={check.icon} className="size-6" /></span>
                        <div>
                            <h1 className="font-display text-2xl font-semibold">{check.name}</h1>
                            <p className="text-sm text-ee-muted">{check.description}</p>
                            <p className="mt-1 text-sm">Price: <span className="font-display font-semibold text-ee-cyan">{check.price.formatted}</span> <span className="text-ee-muted">· charged only for a completed result</span></p>
                        </div>
                    </header>

                    {banner && (
                        <Alert tone={banner.tone}>{banner.text} {banner.recharge && <Link href="/wallet" className="font-semibold text-ee-cyan underline">Recharge wallet</Link>}</Alert>
                    )}

                    {(stage === 'submitting' || stage === 'waiting') && <ScanPanel stage={stage} checkName={check.name} />}

                    {stage === 'done' && run && (
                        <div className="space-y-4">
                            <ResultView run={run} />
                            <div className="flex flex-wrap gap-3">
                                <Button variant="secondary" onClick={() => { setStage('form'); setRun(null); setValues({}); keyRef.current = newIdempotencyKey('web'); }}>Run another</Button>
                                <LinkButton href={`/runs/${run.reference}`} variant="ghost">Open result page</LinkButton>
                            </div>
                        </div>
                    )}

                    {stage === 'form' && (
                        <form onSubmit={(e) => { e.preventDefault(); submit(); }} className="space-y-5 rounded-ee border border-ee-border bg-ee-surface p-5" noValidate>
                            <DynamicForm fields={check.form.fields} values={values} errors={errors} onChange={set} />
                            {check.purpose_required && (
                                <Field label="Purpose of this check" htmlFor="purpose" error={errors.purpose} required hint="Recorded with the request for compliance.">
                                    <Textarea id="purpose" rows={2} value={purpose} onChange={(e) => { setPurpose(e.target.value); setErrors((p) => ({ ...p, purpose: undefined })); }} invalid={!!errors.purpose} />
                                </Field>
                            )}
                            {check.consent?.required && (
                                <div className="space-y-1 rounded-ee border border-ee-border bg-ee-bg/60 p-3">
                                    <Checkbox label={check.consent.text} checked={consent} onChange={(v) => { setConsent(v); setErrors((p) => ({ ...p, consent_accepted: undefined })); }} />
                                    {errors.consent_accepted && <p className="pl-7 text-xs text-ee-rose" role="alert">{errors.consent_accepted}</p>}
                                </div>
                            )}
                            {/* The action stays visible at the bottom of the viewport on small screens. */}
                            <div className="sticky bottom-[calc(4.5rem+env(safe-area-inset-bottom))] -mx-5 -mb-5 border-t border-ee-border bg-ee-surface p-4 md:static md:mx-0 md:mb-0 md:border-0 md:bg-transparent md:p-0">
                                <Button type="submit" size="lg" className="w-full sm:w-auto" disabled={insufficient}>{check.action_label}</Button>
                                {insufficient && <p className="mt-2 text-sm text-ee-amber">Your available balance ({wallet.available.formatted}) is below the price. <Link href="/wallet" className="text-ee-cyan underline">Recharge</Link></p>}
                            </div>
                        </form>
                    )}
                </div>
                <aside className="space-y-4">
                    <div className="ee-angle border border-ee-border bg-ee-surface p-5">
                        <p className="flex items-center gap-2 text-xs uppercase tracking-wider text-ee-muted"><Wallet className="size-4" />Available balance</p>
                        <p className="mt-1 font-display text-3xl font-semibold">{wallet.available.formatted}</p>
                        {wallet.reserved.paise > 0 && <p className="text-xs text-ee-amber">{wallet.reserved.formatted} reserved for pending checks</p>}
                    </div>
                    <div className="rounded-ee border border-ee-border bg-ee-surface p-5 text-sm text-ee-muted">
                        <p className="font-medium text-ee-text">How billing works</p>
                        <ul className="mt-2 list-disc space-y-1 pl-4">
                            <li>{check.price.formatted} is reserved when you start.</li>
                            <li>You are charged once for a completed result: Found or Not found.</li>
                            <li>If the check fails, the reservation is released.</li>
                        </ul>
                    </div>
                </aside>
            </div>
            <Modal open={!!priceChange} onClose={() => setPriceChange(null)} title="Price updated"
                footer={<><Button variant="ghost" onClick={() => setPriceChange(null)}>Cancel</Button><Button onClick={() => { const p = priceChange!; setCheck({ ...check, price: p, action_label: `Run check for ${p.formatted}` }); setPriceChange(null); submit(p.paise); }}>Run check for {priceChange?.formatted}</Button></>}>
                <p className="text-sm text-ee-muted">The price of {check.name} changed to <span className="font-semibold text-ee-text">{priceChange?.formatted}</span> since you opened this page. Confirm to continue.</p>
            </Modal>
        </PortalLayout>
    );
}
