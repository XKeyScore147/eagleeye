import { router, useForm } from '@inertiajs/react';
import { KeyRound, Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';
import AdminLayout from '@/Layouts/AdminLayout';
import { Alert, Badge, Button, Card, Checkbox, EmptyState, Field, Input, Modal, Mono, Select, Table, Td } from '@/Components/ui';
import { formatDate } from '@/lib/format';

type Cred = { id: number; name: string; provider: string; environment: 'test' | 'production'; keys: string[]; allowed_hosts: string[]; active: boolean; updated_at: string };

export default function Credentials({ credentials }: { credentials: Cred[] }) {
    const [editing, setEditing] = useState<Cred | 'new' | null>(null);
    const [deleting, setDeleting] = useState<Cred | null>(null);
    const form = useForm<{ name: string; provider: string; environment: string; allowed_hosts: string[]; secrets: { key: string; value: string }[]; remove_keys: string[]; active: boolean }>({ name: '', provider: '', environment: 'test', allowed_hosts: [''], secrets: [], remove_keys: [], active: true });
    const open = (c: Cred | 'new') => {
        form.clearErrors();
        form.setData(c === 'new'
            ? { name: '', provider: '', environment: 'test', allowed_hosts: [''], secrets: [{ key: '', value: '' }], remove_keys: [], active: true }
            : { name: c.name, provider: c.provider, environment: c.environment, allowed_hosts: c.allowed_hosts.length ? c.allowed_hosts : [''], secrets: c.keys.map((k) => ({ key: k, value: '' })), remove_keys: [], active: c.active });
        setEditing(c);
    };
    const existing = editing && editing !== 'new' ? editing.keys : [];
    const errs = form.errors as Record<string, string>;
    const submit = () => {
        form.transform((d) => ({ ...d, allowed_hosts: d.allowed_hosts.map((h) => h.trim().toLowerCase()).filter(Boolean), secrets: d.secrets.filter((s) => s.key) }));
        form.post(editing === 'new' ? '/admin/credentials' : `/admin/credentials/${(editing as Cred).id}`, { preserveScroll: true, onSuccess: () => setEditing(null) });
    };
    return (
        <AdminLayout title="Provider credentials" actions={<Button onClick={() => open('new')}><Plus className="size-4" />Add credential</Button>}>
            <Alert tone="cyan">Secret values are encrypted at rest and are never shown again after saving. Requests can only go to the approved hosts listed on the credential, over HTTPS, to public IP addresses.</Alert>
            <Card className="mt-6">
                {credentials.length === 0 ? <EmptyState icon={KeyRound} title="No credentials">Import a cURL in the API Builder or add one here.</EmptyState> : (
                    <Table head={['Name', 'Environment', 'Secret keys', 'Approved hosts', 'Status', 'Updated', '']}>
                        {credentials.map((c) => (
                            <tr key={c.id}>
                                <Td><span className="font-medium">{c.name}</span><span className="block text-xs text-ee-muted">{c.provider}</span></Td>
                                <Td><Badge tone={c.environment === 'production' ? 'amber' : 'cyan'}>{c.environment}</Badge></Td>
                                <Td>{c.keys.map((k) => <Mono key={k} className="mr-1">{k}</Mono>)}</Td>
                                <Td className="text-xs">{c.allowed_hosts.join(', ')}</Td>
                                <Td><Badge tone={c.active ? 'green' : 'neutral'}>{c.active ? 'Active' : 'Inactive'}</Badge></Td>
                                <Td className="text-xs">{formatDate(c.updated_at)}</Td>
                                <Td><div className="flex gap-1"><Button size="sm" variant="ghost" onClick={() => open(c)}>Edit</Button><Button size="sm" variant="ghost" aria-label={`Delete ${c.name}`} onClick={() => setDeleting(c)}><Trash2 className="size-4" /></Button></div></Td>
                            </tr>
                        ))}
                    </Table>
                )}
            </Card>
            <Modal open={!!deleting} onClose={() => setDeleting(null)} title="Delete credential" footer={<><Button variant="ghost" onClick={() => setDeleting(null)}>Cancel</Button>
                <Button variant="danger" onClick={() => deleting && router.delete(`/admin/credentials/${deleting.id}`, { preserveScroll: true, onFinish: () => setDeleting(null) })}><Trash2 className="size-4" />Delete</Button></>}>
                {deleting && <p className="text-sm">Delete <b>{deleting.name}</b> and its stored secrets ({deleting.keys.join(', ') || 'none'})? This can't be undone. If a check still uses it, nothing is deleted and you'll see which checks to change first.</p>}
            </Modal>
            <Modal wide open={!!editing} onClose={() => setEditing(null)} title={editing === 'new' ? 'Add credential' : 'Edit credential'} footer={<><Button variant="ghost" onClick={() => setEditing(null)}>Cancel</Button><Button onClick={submit} loading={form.processing}>Save</Button></>}>
                <div className="space-y-4">
                    <div className="grid gap-4 sm:grid-cols-3">
                        <Field label="Name" htmlFor="cn" error={errs.name} required><Input id="cn" value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} /></Field>
                        <Field label="Provider" htmlFor="cp" error={errs.provider} required><Input id="cp" value={form.data.provider} onChange={(e) => form.setData('provider', e.target.value)} /></Field>
                        <Field label="Environment" htmlFor="ce"><Select id="ce" value={form.data.environment} onChange={(e) => form.setData('environment', e.target.value)}><option value="test">Test</option><option value="production">Production</option></Select></Field>
                    </div>
                    <div className="space-y-2">
                        <p className="text-sm font-medium">Approved hosts</p>
                        {form.data.allowed_hosts.map((h, i) => (
                            <div key={i}>
                                <div className="flex gap-2"><Input className="min-w-0 flex-1 font-mono text-xs" placeholder="api.provider.com" value={h} onChange={(e) => form.setData('allowed_hosts', form.data.allowed_hosts.map((x, j) => (j === i ? e.target.value : x)))} aria-label="Host" />
                                    <Button variant="ghost" size="sm" aria-label="Remove host" onClick={() => form.setData('allowed_hosts', form.data.allowed_hosts.filter((_, j) => j !== i))}><Trash2 className="size-4" /></Button></div>
                                {errs[`allowed_hosts.${i}`] && <p className="mt-1 text-xs text-ee-rose">{errs[`allowed_hosts.${i}`]}</p>}
                            </div>
                        ))}
                        {errs.allowed_hosts && <p className="text-xs text-ee-rose">{errs.allowed_hosts}</p>}
                        <Button size="sm" variant="ghost" onClick={() => form.setData('allowed_hosts', [...form.data.allowed_hosts, ''])}><Plus className="size-3.5" />Add host</Button>
                    </div>
                    <div className="space-y-2">
                        <p className="text-sm font-medium">Secrets</p>
                        <p className="text-xs text-ee-muted">Reference as <Mono>{'{{credential.key}}'}</Mono>. Leave a value blank to keep the stored secret.</p>
                        {form.data.secrets.map((s, i) => (
                            <div key={i} className="flex items-start gap-2">
                                <div className="w-2/5 min-w-0 shrink-0"><Input className="font-mono text-xs" placeholder="api_key" value={s.key} disabled={existing.includes(s.key) && s.value === '' && !!s.key} onChange={(e) => form.setData('secrets', form.data.secrets.map((x, j) => (j === i ? { ...x, key: e.target.value } : x)))} aria-label="Secret key" /></div>
                                <div className="min-w-0 flex-1"><Input className="font-mono text-xs" type="password" autoComplete="new-password" placeholder={existing.includes(s.key) ? '•••••••• stored' : 'value'} value={s.value} onChange={(e) => form.setData('secrets', form.data.secrets.map((x, j) => (j === i ? { ...x, value: e.target.value } : x)))} aria-label="Secret value" /></div>
                                <Button variant="ghost" size="sm" aria-label="Remove secret" onClick={() => form.setData((d) => ({ ...d, secrets: d.secrets.filter((_, j) => j !== i), remove_keys: existing.includes(s.key) ? [...d.remove_keys, s.key] : d.remove_keys }))}><Trash2 className="size-4" /></Button>
                            </div>
                        ))}
                        <Button size="sm" variant="ghost" onClick={() => form.setData('secrets', [...form.data.secrets, { key: '', value: '' }])}><Plus className="size-3.5" />Add secret</Button>
                    </div>
                    <Checkbox label="Active" checked={form.data.active} onChange={(v) => form.setData('active', v)} />
                </div>
            </Modal>
        </AdminLayout>
    );
}
