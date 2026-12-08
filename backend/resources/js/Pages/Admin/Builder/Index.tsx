import { Link, router, useForm } from '@inertiajs/react';
import { Archive, Plus, Trash2, Workflow } from 'lucide-react';
import { useState } from 'react';
import AdminLayout from '@/Layouts/AdminLayout';
import CheckIcon, { ICON_CHOICES } from '@/Components/CheckIcon';
import { Alert, Badge, Button, Card, EmptyState, Field, Input, LinkButton, Modal, Select, Table, Td, Textarea } from '@/Components/ui';
import { formatDate } from '@/lib/format';

type Archived = { id: number; name: string; slug: string; archived_at: string };

/** Confirm by typing the check's name. Checks customers already ran are archived, not erased. */
export function DeleteCheckModal({ check, onClose }: { check: { id: number; name: string } | null; onClose: () => void }) {
    const form = useForm({ confirm_name: '' });
    const close = () => { form.reset(); form.clearErrors(); onClose(); };
    return (
        <Modal open={!!check} onClose={close} title="Delete check" footer={<><Button variant="ghost" onClick={close}>Cancel</Button>
            <Button variant="danger" disabled={!check || form.data.confirm_name.trim() !== check.name} loading={form.processing}
                onClick={() => check && form.delete(`/admin/api-builder/${check.id}`, { onSuccess: close })}><Trash2 className="size-4" />Delete</Button></>}>
            {check && (
                <div className="space-y-4">
                    <p className="text-sm">This removes <b>{check.name}</b> from the API Builder and the customer portal straight away.</p>
                    <Alert tone="amber">If customers have already run this check, it is <b>archived</b> instead of erased, so their results, charges and receipts stay intact. You can restore an archived check later.</Alert>
                    <Field label={`Type "${check.name}" to confirm`} htmlFor="confirm_name" error={form.errors.confirm_name}>
                        <Input id="confirm_name" autoComplete="off" value={form.data.confirm_name} onChange={(e) => form.setData('confirm_name', e.target.value)} />
                    </Field>
                </div>
            )}
        </Modal>
    );
}

type Row = { id: number; slug: string; name: string; icon: string | null; category: string | null; price: string; enabled: boolean; access_policy: string; published_version: number | null; has_draft: boolean; updated_at: string };

export function CheckDetailsFields({ form, categories }: { form: any; categories: { id: number; name: string }[] }) {
    const set = (k: string, v: unknown) => form.setData(k, v);
    return (
        <div className="grid gap-4 sm:grid-cols-2">
            <Field label="Check name" htmlFor="name" error={form.errors.name} required><Input id="name" value={form.data.name} onChange={(e) => { set('name', e.target.value); if (!form.data.slug_touched) set('slug', e.target.value.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '')); }} /></Field>
            <Field label="Slug" htmlFor="slug" error={form.errors.slug} required hint="Used in URLs."><Input id="slug" className="font-mono" value={form.data.slug} onChange={(e) => { set('slug', e.target.value); set('slug_touched', true); }} /></Field>
            <Field label="Category" htmlFor="cat" error={form.errors.category_id}><Select id="cat" value={form.data.category_id ?? ''} onChange={(e) => set('category_id', e.target.value ? Number(e.target.value) : null)}><option value="">None</option>{categories.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}</Select></Field>
            <Field label="Icon" htmlFor="icon" error={form.errors.icon}>
                <div className="flex items-center gap-2"><span className="grid size-10 shrink-0 place-items-center rounded-ee border border-ee-border bg-ee-bg text-ee-cyan"><CheckIcon name={form.data.icon} /></span>
                    <Select id="icon" value={form.data.icon ?? ''} onChange={(e) => set('icon', e.target.value)}>{ICON_CHOICES.map((i) => <option key={i} value={i}>{i.replace(/_/g, ' ')}</option>)}</Select></div>
            </Field>
            <Field label="Default price (₹)" htmlFor="price" error={form.errors.default_price_rupees} required><Input id="price" inputMode="decimal" value={form.data.default_price_rupees} onChange={(e) => set('default_price_rupees', e.target.value)} /></Field>
            <Field label="Your cost per call (₹)" htmlFor="cost" error={form.errors.provider_cost_rupees} hint="What the provider charges you. Used for profit and loss; customers never see it."><Input id="cost" inputMode="decimal" placeholder="e.g. 2.50" value={form.data.provider_cost_rupees ?? ''} onChange={(e) => set('provider_cost_rupees', e.target.value)} /></Field>
            <Field label="Provider bills you for" htmlFor="basis" error={form.errors.provider_cost_basis}><Select id="basis" value={form.data.provider_cost_basis ?? 'every_call'} onChange={(e) => set('provider_cost_basis', e.target.value)}><option value="every_call">Every call (even errors)</option><option value="completed">Completed results only (Found or Not found)</option><option value="found">Found results only</option></Select></Field>
            <Field label="Who can use it" htmlFor="access" error={form.errors.access_policy}><Select id="access" value={form.data.access_policy} onChange={(e) => set('access_policy', e.target.value)}><option value="all">All approved users</option><option value="grant">Only users granted access</option></Select></Field>
            <Field label="Daily limit per user" htmlFor="dl" error={form.errors.daily_limit_per_user} hint="Blank for no limit."><Input id="dl" inputMode="numeric" value={form.data.daily_limit_per_user ?? ''} onChange={(e) => set('daily_limit_per_user', e.target.value === '' ? null : e.target.value)} /></Field>
            <Field label="Monthly limit per user" htmlFor="ml" error={form.errors.monthly_limit_per_user}><Input id="ml" inputMode="numeric" value={form.data.monthly_limit_per_user ?? ''} onChange={(e) => set('monthly_limit_per_user', e.target.value === '' ? null : e.target.value)} /></Field>
            <div className="sm:col-span-2"><Field label="Description" htmlFor="desc" error={form.errors.description} hint="Shown on the check card customers see."><Textarea id="desc" rows={2} value={form.data.description ?? ''} onChange={(e) => set('description', e.target.value)} /></Field></div>
        </div>
    );
}

export default function Index({ checks, categories, archived = [] }: { checks: Row[]; categories: { id: number; name: string }[]; archived?: Archived[] }) {
    const [open, setOpen] = useState(false);
    const [deleting, setDeleting] = useState<Row | null>(null);
    const form = useForm<Record<string, any>>({ name: '', slug: '', slug_touched: false, category_id: categories[0]?.id ?? null, icon: 'verified', description: '', default_price_rupees: '', provider_cost_rupees: '', provider_cost_basis: 'every_call', access_policy: 'all', daily_limit_per_user: null, monthly_limit_per_user: null });
    return (
        <AdminLayout title="API Builder" actions={<div className="flex gap-2"><LinkButton variant="secondary" href="/admin/credentials">Credentials</LinkButton><Button onClick={() => setOpen(true)}><Plus className="size-4" />Create check</Button></div>}>
            <Card>
                {checks.length === 0 ? <EmptyState icon={Workflow} title="No checks yet">Create a check, then import the provider's cURL to build it.</EmptyState> : (
                    <Table head={['Check', 'Category', 'Price', 'Live version', 'Status', 'Updated', '']}>
                        {checks.map((c) => (
                            <tr key={c.id} className="hover:bg-ee-raised/40">
                                <Td><Link href={`/admin/api-builder/${c.id}`} className="flex items-center gap-3 hover:text-ee-cyan"><span className="grid size-9 place-items-center rounded-ee border border-ee-border bg-ee-bg text-ee-cyan"><CheckIcon name={c.icon} className="size-4" /></span><span><span className="block font-medium">{c.name}</span><span className="font-mono text-xs text-ee-muted">{c.slug}</span></span></Link></Td>
                                <Td>{c.category ?? '—'}</Td>
                                <Td>{c.price}</Td>
                                <Td>{c.published_version ? `v${c.published_version}` : <span className="text-ee-faint">Not published</span>}{c.has_draft && <span className="ml-2"><Badge tone="amber">Draft</Badge></span>}</Td>
                                <Td><Badge tone={c.enabled && c.published_version ? 'green' : 'neutral'}>{c.enabled ? (c.published_version ? 'Live' : 'Enabled') : 'Disabled'}</Badge></Td>
                                <Td className="text-xs">{formatDate(c.updated_at)}</Td>
                                <Td><Button size="sm" variant="ghost" aria-label={`Delete ${c.name}`} onClick={() => setDeleting(c)}><Trash2 className="size-4" /></Button></Td>
                            </tr>
                        ))}
                    </Table>
                )}
            </Card>
            {archived.length > 0 && (
                <Card className="mt-6" title={<span className="inline-flex items-center gap-2"><Archive className="size-4" />Archived checks</span> as any}>
                    <p className="mb-3 text-sm text-ee-muted">Hidden from customers and can't be run. Past results and charges still show them.</p>
                    <Table head={['Check', 'Archived', '']}>
                        {archived.map((a) => (
                            <tr key={a.id}>
                                <Td><span className="block font-medium">{a.name}</span><span className="font-mono text-xs text-ee-muted">{a.slug}</span></Td>
                                <Td className="text-xs">{formatDate(a.archived_at)}</Td>
                                <Td><Button size="sm" variant="ghost" onClick={() => router.post(`/admin/api-builder/${a.id}/restore`)}>Restore</Button></Td>
                            </tr>
                        ))}
                    </Table>
                </Card>
            )}
            <DeleteCheckModal check={deleting} onClose={() => setDeleting(null)} />
            <Modal wide open={open} onClose={() => setOpen(false)} title="Create check" footer={<><Button variant="ghost" onClick={() => setOpen(false)}>Cancel</Button><Button loading={form.processing} onClick={() => form.post('/admin/api-builder')}>Create and continue</Button></>}>
                <CheckDetailsFields form={form} categories={categories} />
            </Modal>
        </AdminLayout>
    );
}
