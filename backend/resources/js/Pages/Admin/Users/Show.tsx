import { uuid } from '@/lib/api';
import { Link, router, useForm, usePage } from '@inertiajs/react';
import { ArchiveRestore, ArrowLeft, BadgeCheck, KeyRound, LogOut, Pencil, Plus, ShieldOff, Trash2, Undo2, UserCheck } from 'lucide-react';
import { useState } from 'react';
import AdminLayout from '@/Layouts/AdminLayout';
import { Alert, Badge, Button, Card, Checkbox, Field, Input, Modal, Mono, OutcomeBadge, Select, Table, Td, Textarea, cx, statusTone } from '@/Components/ui';
import { formatDate, formatPaise, rupeesToPaise } from '@/lib/format';
import { LedgerRow, Money, WalletSummary } from '@/types';

type CheckRow = { id: number; slug: string; name: string; access_policy: string; live: boolean; default_price: Money; rule: { granted: boolean; price_override_paise: number | null; daily_limit: number | null } | null; effective_access: boolean; effective_price: Money };
type Props = {
    profile: { id: number; name: string; email: string; mobile: string; status: string; status_label: string; status_reason: string | null; created_at: string; email_verified: boolean; mobile_verified: boolean; email_verified_at: string | null; mobile_verified_at: string | null;
        deleted: { at: string; by: string; reason: string | null; email: string | null; mobile: string | null } | null };
    wallet: WalletSummary;
    ledger: LedgerRow[];
    checks: CheckRow[];
    runs: { reference: string; check: string; outcome: string | null; status: string; charged: string; failure_code: string | null; at: string }[];
    credit_methods: Record<string, string>;
    can: { adjust_wallet: boolean; pricing: boolean; suspend: boolean; review: boolean; manage: boolean };
    sessions: { id: number; client: string; device_name: string | null; ip_address: string | null; created_at: string | null; last_seen_at: string | null; revoked: boolean }[];
    history: { id: number; action: string; actor: string; at: string | null }[];
    request_key: string;
};

export default function Show({ profile, wallet, ledger, checks, runs, credit_methods, can, request_key, sessions, history }: Props) {
    const [modal, setModal] = useState<null | 'edit' | 'password' | 'delete' | 'reject'>(null);
    const edit = useForm({ name: profile.name, email: profile.email, mobile: profile.mobile, mark_verified: true });
    const pw = useForm({ password: '', sign_out: true });
    const del = useForm({ confirm_email: '', reason: '' });
    const pageErrors = usePage<{ errors: Record<string, string> }>().props.errors;
    const gone = profile.deleted;
    const rej = useForm({ action: 'reject', reason: '' });
    const post = (url: string, data: Record<string, string | boolean> = {}, confirmText?: string) => {
        if (confirmText && !window.confirm(confirmText)) return;
        router.post(url, data, { preserveScroll: true });
    };
    const verifyBtn = (field: 'email' | 'mobile', verified: boolean) => can.review && (
        <button type="button" onClick={() => post(`/admin/users/${profile.id}/verify-contact`, { field, verified: !verified }, verified ? `Mark this ${field} as NOT verified?` : `Mark this ${field} as verified? Do this only if you confirmed it yourself (e.g. on a call).`)}
            className="ml-2 text-xs text-ee-cyan hover:underline">{verified ? 'Undo' : 'Mark verified'}</button>
    );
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
            {gone && (
                <div className="mb-6"><Alert tone="rose" title="This account is deleted">
                    <p>Deleted {formatDate(gone.at)} by {gone.by}.{gone.reason && <> Reason: {gone.reason}</>}</p>
                    <p className="mt-1">They can't sign in. All their details, ID documents, wallet history, checks and audit records below are kept. Their email and mobile are free, so they can open a new account.</p>
                    {pageErrors.restore && <p className="mt-2 font-medium">{pageErrors.restore}</p>}
                    {can.manage && <Button className="mt-3" variant="secondary" size="sm" onClick={() => confirm('Restore this account with its original email and mobile? They will need a new password to sign in.') && router.post(`/admin/users/${profile.id}/restore`, {}, { preserveScroll: true })}><ArchiveRestore className="size-4" />Restore account</Button>}
                </Alert></div>
            )}
            <div className="grid grid-cols-1 gap-6 xl:grid-cols-[minmax(0,1fr)_360px]">
                <div className="space-y-6">
                    <Card title="Profile" actions={gone ? <Badge tone="rose">Deleted</Badge> : <Badge tone={statusTone(profile.status)}>{profile.status_label}</Badge>}>
                        <dl className="grid gap-3 text-sm sm:grid-cols-2">
                            <div><dt className="text-ee-muted">User ID</dt><dd className="font-mono">#{profile.id}</dd></div>
                            <div><dt className="text-ee-muted">Joined</dt><dd>{formatDate(profile.created_at)}</dd></div>
                            <div><dt className="text-ee-muted">Email</dt><dd>{gone?.email ?? profile.email} {profile.email_verified ? <Badge tone="green">Verified</Badge> : <Badge tone="amber">Not verified</Badge>}{!gone && verifyBtn('email', profile.email_verified)}</dd></div>
                            <div><dt className="text-ee-muted">Mobile</dt><dd>{gone?.mobile ?? profile.mobile} {profile.mobile_verified ? <Badge tone="green">Verified</Badge> : <Badge tone="amber">Not verified</Badge>}{!gone && verifyBtn('mobile', profile.mobile_verified)}</dd></div>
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

                    <Card title="Sign-ins">
                        <Table head={['Device', 'Client', 'IP', 'Signed in', 'Last seen', '']} empty={sessions.length === 0 ? <p className="p-4 text-sm text-ee-muted">No app sign-ins yet.</p> : undefined}>
                            {sessions.map((x) => (
                                <tr key={x.id}>
                                    <Td>{x.device_name ?? '—'}</Td><Td>{x.client}</Td><Td mono>{x.ip_address ?? '—'}</Td>
                                    <Td className="text-xs">{x.created_at ? formatDate(x.created_at) : '—'}</Td><Td className="text-xs">{x.last_seen_at ? formatDate(x.last_seen_at) : '—'}</Td>
                                    <Td>{x.revoked ? <Badge tone="neutral" icon={false}>Signed out</Badge> : <Badge tone="green" icon={false}>Active</Badge>}</Td>
                                </tr>
                            ))}
                        </Table>
                    </Card>

                    <Card title="Account history">
                        {history.length === 0 ? <p className="text-sm text-ee-muted">Nothing recorded yet.</p> : (
                            <ol className="space-y-2 text-sm">
                                {history.map((h) => (
                                    <li key={h.id} className="flex flex-wrap gap-x-3"><span className="w-40 shrink-0 text-xs text-ee-muted">{h.at ? formatDate(h.at) : ''}</span><Mono>{h.action}</Mono><span className="text-ee-muted">by {h.actor}</span></li>
                                ))}
                            </ol>
                        )}
                    </Card>
                </div>
                <aside className="space-y-6">
                    {can.manage && !gone && (
                        <Card title="Account controls">
                            <div className="grid gap-2">
                                <Button variant="secondary" onClick={() => { edit.setData({ name: profile.name, email: profile.email, mobile: profile.mobile, mark_verified: true }); edit.clearErrors(); setModal('edit'); }}><Pencil className="size-4" />Edit name, email, mobile</Button>
                                {profile.status !== 'approved' && profile.status !== 'suspended' && <Button variant="secondary" onClick={() => post(`/admin/users/${profile.id}/status`, { action: 'approve' }, 'Approve this customer now? They can run checks once their wallet has money.')}><UserCheck className="size-4" />Approve now</Button>}
                                {profile.status !== 'rejected' && profile.status !== 'approved' && profile.status !== 'suspended' && <Button variant="secondary" onClick={() => { rej.reset(); setModal('reject'); }}><ShieldOff className="size-4" />Reject</Button>}
                                {!(profile.email_verified && profile.mobile_verified) && <Button variant="secondary" onClick={() => post(`/admin/users/${profile.id}/verify-contact`, { field: 'both', verified: true }, 'Mark the email and mobile as verified? Do this only if you confirmed them yourself.')}><BadgeCheck className="size-4" />Approve contact details</Button>}
                                <Button variant="secondary" onClick={() => { pw.reset(); pw.clearErrors(); setModal('password'); }}><KeyRound className="size-4" />Set new password</Button>
                                <Button variant="secondary" onClick={() => post(`/admin/users/${profile.id}/sign-out`, {}, 'Sign this customer out of the app and the web portal on every device?')}><LogOut className="size-4" />Sign out everywhere</Button>
                                {can.review && <Link href={`/admin/approvals/${profile.id}`} className="text-center text-sm text-ee-cyan hover:underline">Suspend / reinstate and documents →</Link>}
                                <Button variant="danger" onClick={() => { del.reset(); del.clearErrors(); setModal('delete'); }}><Trash2 className="size-4" />Delete customer</Button>
                            </div>
                        </Card>
                    )}
                    <div className="ee-angle border border-ee-cyan/30 bg-ee-surface p-5">
                        <p className="text-xs uppercase tracking-wider text-ee-muted">Available</p>
                        <p className="font-display text-3xl font-semibold">{wallet.available.formatted}</p>
                        <dl className="mt-3 grid grid-cols-2 gap-2 text-sm">
                            <div><dt className="text-ee-muted">Posted</dt><dd>{wallet.posted.formatted}</dd></div>
                            <div><dt className="text-ee-muted">Reserved</dt><dd className={wallet.reserved.paise ? 'text-ee-amber' : ''}>{wallet.reserved.formatted}</dd></div>
                        </dl>
                        {can.adjust_wallet && <Button className="mt-4 w-full" onClick={() => { credit.reset(); credit.setData('request_key', uuid()); setStep('edit'); setCreditOpen(true); }}><Plus className="size-4" />Add Credit</Button>}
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
            <Modal open={modal === 'edit'} onClose={() => setModal(null)} title="Edit customer" footer={<><Button variant="ghost" onClick={() => setModal(null)}>Cancel</Button><Button loading={edit.processing} onClick={() => edit.put(`/admin/users/${profile.id}/profile`, { preserveScroll: true, onSuccess: () => setModal(null) })}>Save</Button></>}>
                <div className="space-y-4">
                    <Field label="Full name" htmlFor="en" error={edit.errors.name}><Input id="en" value={edit.data.name} onChange={(e) => edit.setData('name', e.target.value)} /></Field>
                    <Field label="Email" htmlFor="ee" error={edit.errors.email}><Input id="ee" type="email" value={edit.data.email} onChange={(e) => edit.setData('email', e.target.value)} /></Field>
                    <Field label="Mobile (with country code)" htmlFor="em" error={edit.errors.mobile}><Input id="em" inputMode="tel" value={edit.data.mobile} onChange={(e) => edit.setData('mobile', e.target.value)} /></Field>
                    <Checkbox id="emv" label="I confirmed the new email / mobile (keep them verified)" checked={edit.data.mark_verified} onChange={(v) => edit.setData('mark_verified', v)} />
                    <p className="text-xs text-ee-muted">Untick to make the customer verify a changed email or mobile by OTP. The change is recorded in the audit log.</p>
                </div>
            </Modal>
            <Modal open={modal === 'password'} onClose={() => setModal(null)} title="Set new password" footer={<><Button variant="ghost" onClick={() => setModal(null)}>Cancel</Button><Button loading={pw.processing} onClick={() => pw.post(`/admin/users/${profile.id}/password`, { preserveScroll: true, onSuccess: () => setModal(null) })}>Set password</Button></>}>
                <div className="space-y-4">
                    <Field label="New password" htmlFor="np" error={pw.errors.password} hint="At least 8 characters with a letter and a number. Leave empty to generate one (shown to you once)."><Input id="np" type="text" autoComplete="off" value={pw.data.password} onChange={(e) => pw.setData('password', e.target.value)} /></Field>
                    <Checkbox id="so" label="Also sign them out on every device" checked={pw.data.sign_out} onChange={(v) => pw.setData('sign_out', v)} />
                </div>
            </Modal>
            <Modal open={modal === 'reject'} onClose={() => setModal(null)} title="Reject customer" footer={<><Button variant="ghost" onClick={() => setModal(null)}>Cancel</Button><Button variant="danger" loading={rej.processing} onClick={() => rej.post(`/admin/users/${profile.id}/status`, { preserveScroll: true, onSuccess: () => setModal(null) })}>Reject</Button></>}>
                <Field label="Reason (sent to the customer)" htmlFor="rr" error={rej.errors.reason} required><Textarea id="rr" rows={3} value={rej.data.reason} onChange={(e) => rej.setData('reason', e.target.value)} /></Field>
            </Modal>
            <Modal open={modal === 'delete'} onClose={() => setModal(null)} title="Delete customer" footer={<><Button variant="ghost" onClick={() => setModal(null)}>Cancel</Button><Button variant="danger" disabled={del.data.confirm_email !== profile.email} loading={del.processing} onClick={() => del.delete(`/admin/users/${profile.id}`)}>Delete account</Button></>}>
                <div className="space-y-4 text-sm">
                    <Alert tone="rose">They are signed out everywhere and can no longer sign in. <b>Nothing is erased:</b> their details, ID documents, wallet history, checks and audit records stay under Users → Deleted, and you can restore the account later. {wallet.available.paise > 0 && <>The remaining balance of <b>{wallet.available.formatted}</b> goes to billing review for a refund.</>}</Alert>
                    <Field label="Reason (optional, staff only)" htmlFor="dr" error={(del.errors as Record<string, string>).reason}><Input id="dr" value={del.data.reason} onChange={(e) => del.setData('reason', e.target.value)} /></Field>
                    <Field label={<>Type <Mono>{profile.email}</Mono> to confirm</>} htmlFor="de" error={del.errors.confirm_email}><Input id="de" value={del.data.confirm_email} onChange={(e) => del.setData('confirm_email', e.target.value)} /></Field>
                </div>
            </Modal>
        </AdminLayout>
    );
}
