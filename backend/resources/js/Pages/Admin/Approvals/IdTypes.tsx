import { Link, useForm } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import { useState } from 'react';
import AdminLayout from '@/Layouts/AdminLayout';
import { Badge, Button, Card, Checkbox, Field, Input, Modal, Select, Table, Td } from '@/Components/ui';

type IdType = { id: number; code: string; name: string; number_required: boolean; number_pattern: string | null; number_hint: string | null; document_requirement: string; active: boolean; sort_order: number };

export default function IdTypes({ types }: { types: IdType[] }) {
    const blank = { code: '', name: '', number_required: true, number_pattern: '', number_hint: '', document_requirement: 'required', active: true, sort_order: types.length + 1 };
    const [editing, setEditing] = useState<IdType | null | 'new'>(null);
    const form = useForm<typeof blank>(blank);
    const edit = (t: IdType | 'new') => { form.setData(t === 'new' ? blank : { ...t, number_pattern: t.number_pattern ?? '', number_hint: t.number_hint ?? '' }); setEditing(t); };
    const save = () => form.post(`/admin/approvals/id-types${editing && editing !== 'new' ? `/${editing.id}` : ''}`, { onSuccess: () => setEditing(null) });
    return (
        <AdminLayout title="ID types" actions={<Button onClick={() => edit('new')}>Add ID type</Button>}>
            <Link href="/admin/approvals" className="mb-4 inline-flex items-center gap-1 text-sm text-ee-muted hover:text-ee-cyan"><ArrowLeft className="size-4" />Approvals</Link>
            <Card>
                <Table head={['Name', 'Code', 'Number', 'Document', 'Status', '']}>
                    {types.map((t) => (
                        <tr key={t.id}>
                            <Td>{t.name}</Td><Td mono>{t.code}</Td>
                            <Td>{t.number_required ? <span>Required <span className="font-mono text-xs text-ee-muted">{t.number_pattern}</span></span> : 'Not required'}</Td>
                            <Td>{t.document_requirement}</Td>
                            <Td><Badge tone={t.active ? 'green' : 'neutral'}>{t.active ? 'Active' : 'Hidden'}</Badge></Td>
                            <Td><Button size="sm" variant="ghost" onClick={() => edit(t)}>Edit</Button></Td>
                        </tr>
                    ))}
                </Table>
            </Card>
            <Modal open={editing !== null} onClose={() => setEditing(null)} title={editing === 'new' ? 'Add ID type' : 'Edit ID type'} footer={<Button onClick={save} loading={form.processing}>Save</Button>}>
                <div className="grid gap-4 sm:grid-cols-2">
                    <Field label="Name" error={form.errors.name}><Input value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} /></Field>
                    <Field label="Code" error={form.errors.code}><Input value={form.data.code} onChange={(e) => form.setData('code', e.target.value)} /></Field>
                    <Field label="Number pattern (regex)" error={form.errors.number_pattern}><Input className="font-mono" value={form.data.number_pattern} onChange={(e) => form.setData('number_pattern', e.target.value)} /></Field>
                    <Field label="Number hint"><Input value={form.data.number_hint} onChange={(e) => form.setData('number_hint', e.target.value)} /></Field>
                    <Field label="ID document"><Select value={form.data.document_requirement} onChange={(e) => form.setData('document_requirement', e.target.value)}><option value="required">Required</option><option value="optional">Optional</option><option value="none">Not collected</option></Select></Field>
                    <Field label="Sort order"><Input type="number" value={form.data.sort_order} onChange={(e) => form.setData('sort_order', Number(e.target.value))} /></Field>
                    <Checkbox label="ID number required" checked={form.data.number_required} onChange={(v) => form.setData('number_required', v)} />
                    <Checkbox label="Offered at signup" checked={form.data.active} onChange={(v) => form.setData('active', v)} />
                </div>
            </Modal>
        </AdminLayout>
    );
}
