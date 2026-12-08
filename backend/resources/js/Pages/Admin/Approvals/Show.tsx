import { router, Link, useForm } from '@inertiajs/react';
import { ArrowLeft, CheckCircle2, Circle, ExternalLink, FileText, Lock } from 'lucide-react';
import { useState } from 'react';
import AdminLayout from '@/Layouts/AdminLayout';
import { Badge, Button, Card, Checkbox, Field, Modal, Textarea, statusTone } from '@/Components/ui';
import { formatDate, humanize } from '@/lib/format';

type Props = {
    applicant: { id: number; name: string; email: string; mobile: string; email_verified_at: string | null; mobile_verified_at: string | null; status: string; status_label: string; created_at: string };
    application: { id_type: string | null; id_number_masked: string | null; intended_use: string | null; submitted_at: string | null; submission_count: number; reviewer_message: string | null; requested_fields: string[] };
    documents: { id: number; side: string; name: string; mime: string; size_bytes: number; uploaded_at: string }[];
    requirements: { key: string; label: string; done: boolean }[];
    decisions: { action: string; reason: string | null; internal_note: string | null; requested_fields: string[] | null; admin: string; from: string; to: string; at: string }[];
    policy: { policy: string; version: string; accepted_at: string }[];
    actions: string[];
    requestable_fields: string[];
};

const ACTION_LABEL: Record<string, string> = { approve: 'Approve', request_info: 'Request more information', reject: 'Reject', suspend: 'Suspend', reinstate: 'Reinstate' };

export default function Show({ applicant, application, documents, requirements, decisions, policy, actions, requestable_fields }: Props) {
    const [action, setAction] = useState<string | null>(null);
    const form = useForm({ action: '', reason: '', internal_note: '', requested_fields: [] as string[] });
    const open = (a: string) => { form.setData({ action: a, reason: '', internal_note: '', requested_fields: [] }); form.clearErrors(); setAction(a); };
    const submit = () => form.post(`/admin/approvals/${applicant.id}/decision`, { preserveScroll: true, onSuccess: () => setAction(null) });

    return (
        <AdminLayout title={applicant.name}>
            <Link href="/admin/approvals" className="mb-4 inline-flex items-center gap-1 text-sm text-ee-muted hover:text-ee-cyan"><ArrowLeft className="size-4" />Approvals</Link>
            <div className="grid grid-cols-1 gap-6 xl:grid-cols-[minmax(0,1fr)_340px]">
                <div className="space-y-6">
                    <Card title="Applicant" actions={<Badge tone={statusTone(applicant.status)}>{applicant.status_label}</Badge>}>
                        <dl className="grid gap-4 text-sm sm:grid-cols-2">
                            <div><dt className="text-ee-muted">Full name</dt><dd>{applicant.name}</dd></div>
                            <div><dt className="text-ee-muted">Account created</dt><dd>{formatDate(applicant.created_at)}</dd></div>
                            <div><dt className="text-ee-muted">Email</dt><dd className="flex items-center gap-2">{applicant.email}{applicant.email_verified_at ? <Badge tone="green">Verified</Badge> : <><Badge tone="amber">Unverified</Badge><button type="button" className="text-xs text-ee-cyan hover:underline" onClick={() => window.confirm('Mark this email as verified? Do this only if you confirmed it yourself (e.g. on a call).') && router.post(`/admin/users/${applicant.id}/verify-contact`, { field: 'email', verified: true }, { preserveScroll: true })}>Mark verified</button></>}</dd></div>
                            <div><dt className="text-ee-muted">Mobile</dt><dd className="flex items-center gap-2">{applicant.mobile}{applicant.mobile_verified_at ? <Badge tone="green">Verified</Badge> : <><Badge tone="amber">Unverified</Badge><button type="button" className="text-xs text-ee-cyan hover:underline" onClick={() => window.confirm('Mark this mobile as verified? Do this only if you confirmed it yourself (e.g. on a call).') && router.post(`/admin/users/${applicant.id}/verify-contact`, { field: 'mobile', verified: true }, { preserveScroll: true })}>Mark verified</button></>}</dd></div>
                            <div><dt className="text-ee-muted">ID proof</dt><dd>{application.id_type ?? '—'}</dd></div>
                            {application.id_number_masked && <div><dt className="text-ee-muted">ID number</dt><dd className="font-mono">{application.id_number_masked}</dd></div>}
                            <div className="sm:col-span-2"><dt className="text-ee-muted">Intended use</dt><dd className="whitespace-pre-line">{application.intended_use ?? '—'}</dd></div>
                            <div><dt className="text-ee-muted">Submitted</dt><dd>{formatDate(application.submitted_at)}{application.submission_count > 1 && ` (submission ${application.submission_count})`}</dd></div>
                            <div><dt className="text-ee-muted">Policies accepted</dt><dd>{policy.map((p) => `${humanize(p.policy)} v${p.version}`).join(', ') || '—'}</dd></div>
                        </dl>
                    </Card>
                    <Card title="ID documents" actions={<span className="flex items-center gap-1 text-xs text-ee-faint"><Lock className="size-3.5" />Views are logged</span>}>
                        {documents.length === 0 ? <p className="text-sm text-ee-muted">No document uploaded.</p> : (
                            <div className="grid gap-4 sm:grid-cols-2">
                                {documents.map((d) => (
                                    <figure key={d.id} className="overflow-hidden rounded-ee border border-ee-border bg-ee-bg">
                                        {d.mime.startsWith('image/') ? (
                                            <img src={`/admin/documents/${d.id}`} alt={`${d.side} of ID document`} className="max-h-72 w-full object-contain" loading="lazy" />
                                        ) : (
                                            <div className="flex h-40 items-center justify-center"><FileText className="size-10 text-ee-faint" /></div>
                                        )}
                                        <figcaption className="flex items-center justify-between gap-2 border-t border-ee-border px-3 py-2 text-xs">
                                            <span>{humanize(d.side)} · {(d.size_bytes / 1024).toFixed(0)} KB</span>
                                            <a href={`/admin/documents/${d.id}`} target="_blank" rel="noreferrer" className="inline-flex items-center gap-1 text-ee-cyan hover:underline">Open<ExternalLink className="size-3" /></a>
                                        </figcaption>
                                    </figure>
                                ))}
                            </div>
                        )}
                    </Card>
                    <Card title="Decision history">
                        {decisions.length === 0 ? <p className="text-sm text-ee-muted">No decisions yet.</p> : (
                            <ol className="space-y-4">
                                {decisions.map((d, i) => (
                                    <li key={i} className="border-l-2 border-ee-border-strong pl-4 text-sm">
                                        <p><span className="font-medium">{ACTION_LABEL[d.action] ?? d.action}</span> <span className="text-ee-muted">by {d.admin} · {formatDate(d.at)}</span></p>
                                        {d.reason && <p className="mt-1">Customer message: {d.reason}</p>}
                                        {d.requested_fields && <p className="mt-1 text-ee-muted">Requested: {d.requested_fields.map(humanize).join(', ')}</p>}
                                        {d.internal_note && <p className="mt-1 rounded bg-ee-amber/10 px-2 py-1 text-ee-amber">Internal note: {d.internal_note}</p>}
                                    </li>
                                ))}
                            </ol>
                        )}
                    </Card>
                </div>
                <aside className="space-y-6">
                    <Card title="Decision">
                        <div className="space-y-2">
                            {actions.length === 0 && <p className="text-sm text-ee-muted">No actions available for this status.</p>}
                            {actions.map((a) => (
                                <Button key={a} className="w-full" variant={a === 'approve' || a === 'reinstate' ? 'primary' : a === 'reject' || a === 'suspend' ? 'danger' : 'secondary'} onClick={() => open(a)}>{ACTION_LABEL[a]}</Button>
                            ))}
                        </div>
                    </Card>
                    <Card title="Checklist">
                        <ul className="space-y-2 text-sm">
                            {requirements.map((r) => (
                                <li key={r.key} className="flex items-center gap-2">
                                    {r.done ? <CheckCircle2 className="size-4 text-ee-green" aria-label="Done" /> : <Circle className="size-4 text-ee-faint" aria-label="Not done" />}
                                    <span className={r.done ? '' : 'text-ee-muted'}>{r.label}</span>
                                </li>
                            ))}
                        </ul>
                    </Card>
                </aside>
            </div>
            <Modal open={!!action} onClose={() => setAction(null)} title={action ? ACTION_LABEL[action] : ''}
                footer={<><Button variant="ghost" onClick={() => setAction(null)}>Cancel</Button><Button variant={action === 'reject' || action === 'suspend' ? 'danger' : 'primary'} onClick={submit} loading={form.processing}>Confirm</Button></>}>
                <div className="space-y-4">
                    {(form.errors as Record<string, string>).error && <p className="text-sm text-ee-rose">{(form.errors as Record<string, string>).error}</p>}
                    {action === 'request_info' && (
                        <Field label="Fields the applicant must update" error={form.errors.requested_fields}>
                            <div className="grid grid-cols-2 gap-2">
                                {requestable_fields.map((f) => (
                                    <Checkbox key={f} label={humanize(f)} checked={form.data.requested_fields.includes(f)} onChange={(v) => form.setData('requested_fields', v ? [...form.data.requested_fields, f] : form.data.requested_fields.filter((x) => x !== f))} />
                                ))}
                            </div>
                        </Field>
                    )}
                    {action !== 'approve' && action !== 'reinstate' && (
                        <Field label="Message to the applicant" htmlFor="reason" error={form.errors.reason} required hint="Shown to the customer when they sign in, and in the notification.">
                            <Textarea id="reason" rows={3} value={form.data.reason} onChange={(e) => form.setData('reason', e.target.value)} />
                        </Field>
                    )}
                    <Field label="Internal note (staff only)" htmlFor="note" hint="Never shown to the applicant.">
                        <Textarea id="note" rows={2} value={form.data.internal_note} onChange={(e) => form.setData('internal_note', e.target.value)} />
                    </Field>
                </div>
            </Modal>
        </AdminLayout>
    );
}
