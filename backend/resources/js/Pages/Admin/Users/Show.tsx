import { Link, useForm } from '@inertiajs/react';
import { ArrowLeft, Plus, Undo2 } from 'lucide-react';
import { useState } from 'react';
import AdminLayout from '@/Layouts/AdminLayout';
import { Alert, Badge, Button, Card, Checkbox, Field, Input, Modal, Mono, OutcomeBadge, Select, Table, Td, Textarea, cx, statusTone } from '@/Components/ui';
import { formatDate, formatPaise, rupeesToPaise } from '@/lib/format';
import { LedgerRow, Money, WalletSummary } from '@/types';

type CheckRow = { id: number; slug: string; name: string; access_policy: string; live: boolean; default_price: Money; rule: { granted: boolean; price_override_paise: number | null; daily_limit: number | null } | null; effective_access: boolean; effective_price: Money };
type Props = {
    profile: { id: number; name: string; email: string; mobile: string; status: string; status_label: string; status_reason: string | null; created_at: string; email_verified: boolean; mobile_verified: boolean };
    wallet: WalletSummary;
    ledger: LedgerRow[];
    checks: CheckRow[];
    runs: { reference: string; check: string; outcome: string | null; status: string; charged: string; failure_code: string | null; at: string }[];
    credit_methods: Record<string, string>;
    can: { adjust_wallet: boolean; pricing: boolean; suspend: boolean; review: boolean };
    request_key: string;
};

export default function Show({ profile, wallet, ledger, checks, runs, credit_methods, can, request_key }: Props) {
    const [creditOpen, setCreditOpen] = useState(false);
    const [step, setStep] = useState<'edit' | 'confirm'>('edit');
    const credit = useForm({ amount_rupees: '', method: 'bank_transfer', reason: '', external_reference: '', request_key, confirmed: false });
    const amountPaise = rupeesToPaise(credit.data.amount_rupees) ?? 0;

    const [reverse, setReverse] = useState<LedgerRow | null>(null);
    const rev = useForm({ reason: '', confirmed: false });

    const [ruleFor, setRuleFor] = useState<CheckRow | null>(null);
    const rule = useForm({ mode: 'default', price_override_paise: '' as string | number | null, daily_limit: '' as string | number | null });
    const openRule = (c: CheckRow) => {
        rule.setData({ mode: c.rule ? (c.rule.granted ? 'grant' : 'deny') : 'default', price_override_paise: c.rule?.price_override_paise != null ? c.rule.price_override_paise / 100 : '', daily_limit: c.rule?.daily_limit ?? '' });
        setRuleFor(c);
    };
    const saveRule = () => {
        rule.transform((d) => ({ mode: d.mode, price_override_paise: d.price_override_paise === '' || d.price_override_paise === null ? null : Math.round(Number(d.price_override_paise) * 100), daily_limit: d.daily_limit === '' ? null : Number(d.daily_limit) }));
        rule.put(`/admin/users/${profile.id}/checks/${ruleFor!.id}`, { preserveScroll: true, onSuccess: () => setRuleFor(null) });
    };

    return (
        <AdminLayout title={profile.name}>
            <Link href="/admin/users" className="mb-4 inline-flex items-center gap-1 text-sm text-ee-muted hover:text-ee-cyan"><ArrowLeft className="size-4" />Users</Link>
            <div className="grid gap-6 xl:grid-cols-[minmax(0,1fr)_360px]">
                <div className="space-y-6">
                    <Card title="Profile" actions={<Badge tone={statusTone(profile.status)}>{profile.status_label}</Badge>}>
                        <dl className="grid gap-3 text-sm sm:grid-cols-2">
                            <div><dt className="text-ee-muted">User ID</dt><dd className="font-mono">#{profile.id}</dd></div>
                            <div><dt className="text-ee-muted">Joined</dt><dd>{formatDate(profile.created_at)}</dd></div>
                            <div><dt className="text-ee-muted">Email</dt><dd>{profile.email} {profile.email_verified && <Badge tone="green">Verified</Badge>}</dd></div>
                            <div><dt className="text-ee-muted">Mobile</dt><dd>{profile.mobile} {profile.mobile_verified && <Badge tone="green">Verified</Badge>}</dd></div>
                            {profile.status_reason && <div className="sm:col-span-2"><dt className="text-ee-muted">Status reason</dt><dd>{profile.status_reason}</dd></div>}
                        </dl>
                        {can.review && <div className="mt-4"><Link href={`/admin/approvals/${profile.id}`} className="text-sm text-ee-cyan hover:underline">Application, documents and status actions →</Link></div>}
                    </Card>

                    <Card title="Check access & pricing">
                        <Table head={['Check', 'Policy', 'Access', 'Price', 'Daily limit', '']}>
                            {checks.map((c) => (
                                <tr key={c.id}>
                                    <Td>{c.name}{!c.live && <span className="block text-xs text-ee-faint">Not live</span>}</Td>
                                    <Td>{c.access_policy === 'all' ? 'All approved users' : 'Explicit grant'}</Td>
                                    <Td><Badge tone={c.effective_access ? 'green' : 'rose'}>{c.effective_access ? 'Allowed' : 'Blocked'}</Badge>{c.rule && <span className="block text-xs text-ee-faint">{c.rule.granted ? 'User grant' : 'User deny'}</span>}</Td>
                                    <Td>{c.effective_price.formatted}{c.rule?.price_override_paise != null && <span className="block text-xs text-ee-faint">Default {c.default_price.formatted}</span>}</Td>
                                    <Td>{c.rule?.daily_limit ?? '—'}</Td>
                                    <Td>{can.pricing && <Button size="sm" variant="ghost" onClick={() => openRule(c)}>Edit</Button>}</Td>
                                </tr>
                            ))}
                        </Table>
                    </Card>

                    <Card title="Wallet ledger">
                        <Table head={['Date', 'Entry', 'Amount', 'Balance', 'Reference', '']}>
                            {ledger.map((e) => (
                                <tr key={e.id}>
                                    <Td className="whitespace-nowrap text-xs">{formatDate(e.created_at)}</Td>
                                    <Td><span className="block">{e.label}</span><span className="text-xs text-ee-muted">{e.type_label}{e.admin && ` · by ${e.admin}`}{e.reverses_entry_id && ` · reverses #${e.reverses_entry_id}`}</span>{e.reason && <span className="block text-xs text-ee-faint">{e.reason}</span>}</Td>
                                    <Td className={cx('font-display whitespace-nowrap', e.direction === 'credit' && 'text-ee-green')}>{e.direction === 'credit' ? '+' : ''}{e.amount.formatted}</Td>
                                    <Td className="whitespace-nowrap">{e.balance_after.formatted}</Td>
                                    <Td mono>{e.external_reference ?? e.posting_reference}</Td>
                                    <Td>{can.adjust_wallet && e.reversible && <Button size="sm" variant="ghost" onClick={() => { rev.reset(); setReverse(e); }}><Undo2 className="size-3.5" />Reverse</Button>}</Td>
                                </tr>
                            ))}
                        </Table>
                    </Card>

                    <Card title="Recent checks">
                        <Table head={['Reference', 'Check', 'Outcome', 'Charged', 'When']}>
                            {runs.map((r) => (
                                <tr key={r.reference}>
                                    <Td><Link href={`/admin/activity/${r.reference}`} className="font-mono text-xs text-ee-cyan hover:underline">{r.reference}</Link></Td>
                                    <Td>{r.check}</Td>
                                    <Td><OutcomeBadge outcome={r.outcome} />{r.failure_code && <span className="block text-xs text-ee-faint">{r.failure_code}</span>}</Td>
                                    <Td>{r.charged}</Td>
                                    <Td className="text-xs">{formatDate(r.at)}</Td>
                                </tr>
                            ))}
                        </Table>
                    </Card>
                </div>
                <aside className="space-y-6">
                    <div className="ee-angle border border-ee-cyan/30 bg-ee-surface p-5">
                        <p className="text-xs uppercase tracking-wider text-ee-muted">Available</p>
                        <p className="font-display text-3xl font-semibold">{wallet.available.formatted}</p>
                        <dl className="mt-3 grid grid-cols-2 gap-2 text-sm">
                            <div><dt className="text-ee-muted">Posted</dt><dd>{wallet.posted.formatted}</dd></div>
                            <div><dt className="text-ee-muted">Reserved</dt><dd className={wallet.reserved.paise ? 'text-ee-amber' : ''}>{wallet.reserved.formatted}</dd></div>
                        </dl>
                        {can.adjust_wallet && <Button className="mt-4 w-full" onClick={() => { credit.reset(); credit.setData('request_key', crypto.randomUUID()); setStep('edit'); setCreditOpen(true); }}><Plus className="size-4" />Add Credit</Button>}
                    </div>
                </aside>
            </div>

            <Modal open={creditOpen} onClose={() => setCreditOpen(false)} title={step === 'edit' ? 'Add credit' : 'Confirm credit'}
                footer={step === 'edit'
                    ? <><Button variant="ghost" onClick={() => setCreditOpen(false)}>Cancel</Button><Button disabled={amountPaise <= 0 || credit.data.reason.trim().length < 5} onClick={() => setStep('confirm')}>Review</Button></>
                    : <><Button variant="ghost" onClick={() => setStep('edit')}>Back</Button><Button onClick={() => { credit.setData('confirmed', true); credit.transform((d) => ({ ...d, confirmed: true })); credit.post(`/admin/users/${profile.id}/wallet/credits`, { preserveScroll: true, onSuccess: () => setCreditOpen(false), onError: () => setStep('edit') }); }} loading={credit.processing}>Post credit of {formatPaise(amountPaise)}</Button></>}>
                {step === 'edit' ? (
                    <div className="space-y-4">
                        <div className="grid gap-4 sm:grid-cols-2">
                            <Field label="Amount (₹)" htmlFor="amt" error={credit.errors.amount_rupees} required><Input id="amt" inputMode="decimal" value={credit.data.amount_rupees} onChange={(e) => credit.setData('amount_rupees', e.target.value)} /></Field>
                            <Field label="Type" htmlFor="method" error={credit.errors.method}><Select id="method" value={credit.data.method} onChange={(e) => credit.setData('method', e.target.value)}>{Object.entries(credit_methods).map(([k, v]) => <option key={k} value={k}>{v}</option>)}</Select></Field>
                        </div>
                        <Field label={credit.data.method === 'bank_transfer' ? 'Bank transfer reference (UTR)' : 'Reference (optional)'} htmlFor="ref" error={credit.errors.external_reference} required={credit.data.method === 'bank_transfer'}><Input id="ref" value={credit.data.external_reference} onChange={(e) => credit.setData('external_reference', e.target.value)} /></Field>
                        <Field label="Reason" htmlFor="reason" error={credit.errors.reason} required hint="Visible to the user in their wallet history."><Textarea id="reason" rows={2} value={credit.data.reason} onChange={(e) => credit.setData('reason', e.target.value)} /></Field>
                    </div>
                ) : (
                    <div className="space-y-4 text-sm">
                        <dl className="grid grid-cols-3 gap-3 rounded-ee border border-ee-border bg-ee-bg p-4 text-center">
                            <div><dt className="text-xs text-ee-muted">Balance before</dt><dd className="font-display text-lg">{wallet.posted.formatted}</dd></div>
                            <div><dt className="text-xs text-ee-muted">Credit</dt><dd className="font-display text-lg text-ee-green">+{formatPaise(amountPaise)}</dd></div>
                            <div><dt className="text-xs text-ee-muted">Balance after</dt><dd className="font-display text-lg">{formatPaise(wallet.posted.paise + amountPaise)}</dd></div>
                        </dl>
                        <p><span className="text-ee-muted">Type:</span> {credit_methods[credit.data.method]} {credit.data.external_reference && <>· <Mono>{credit.data.external_reference}</Mono></>}</p>
                        <p><span className="text-ee-muted">Reason:</span> {credit.data.reason}</p>
                        <Alert tone="amber">This posts a ledger credit the user can see. It is recorded in the audit log with your name.</Alert>
                    </div>
                )}
            </Modal>

            <Modal open={!!reverse} onClose={() => setReverse(null)} title="Reverse credit"
                footer={<><Button variant="ghost" onClick={() => setReverse(null)}>Cancel</Button><Button variant="danger" disabled={!rev.data.confirmed || rev.data.reason.length < 5} loading={rev.processing} onClick={() => rev.post(`/admin/ledger/${reverse!.id}/reverse`, { preserveScroll: true, onSuccess: () => setReverse(null) })}>Reverse {reverse?.amount.formatted}</Button></>}>
                <div className="space-y-4 text-sm">
                    <p>A linked debit is posted and the original credit is preserved. If the user has already spent part of it, only the available balance is reversed and the rest is flagged for billing review.</p>
                    {(rev.errors as Record<string, string>).error && <Alert tone="rose">{(rev.errors as Record<string, string>).error}</Alert>}
                    <Field label="Reason" htmlFor="rreason" error={rev.errors.reason} required><Textarea id="rreason" rows={2} value={rev.data.reason} onChange={(e) => rev.setData('reason', e.target.value)} /></Field>
                    <Checkbox label={`I confirm reversing ${reverse?.amount.formatted} from ${profile.name}'s wallet.`} checked={rev.data.confirmed} onChange={(v) => rev.setData('confirmed', v)} />
                </div>
            </Modal>

            <Modal open={!!ruleFor} onClose={() => setRuleFor(null)} title={`${ruleFor?.name}: access & price`} footer={<Button onClick={saveRule} loading={rule.processing}>Save</Button>}>
                <div className="space-y-4">
                    <Field label="Access" htmlFor="mode"><Select id="mode" value={rule.data.mode} onChange={(e) => rule.setData('mode', e.target.value)}>
                        <option value="default">Follow check policy ({ruleFor?.access_policy === 'all' ? 'allowed' : 'blocked'})</option>
                        <option value="grant">Explicitly grant</option>
                        <option value="deny">Explicitly block</option>
                    </Select></Field>
                    <Field label="Price override (₹)" htmlFor="po" hint={`Leave blank to use the default ${ruleFor?.default_price.formatted}.`} error={rule.errors.price_override_paise}><Input id="po" inputMode="decimal" value={rule.data.price_override_paise ?? ''} onChange={(e) => rule.setData('price_override_paise', e.target.value)} /></Field>
                    <Field label="Daily limit" htmlFor="dl" hint="Blank uses the check's limit." error={rule.errors.daily_limit}><Input id="dl" inputMode="numeric" value={rule.data.daily_limit ?? ''} onChange={(e) => rule.setData('daily_limit', e.target.value)} /></Field>
                </div>
            </Modal>
        </AdminLayout>
    );
}
