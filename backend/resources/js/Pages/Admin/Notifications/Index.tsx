import { useForm } from '@inertiajs/react';
import { Mail, MessageSquare } from 'lucide-react';
import { useState } from 'react';
import AdminLayout from '@/Layouts/AdminLayout';
import { Alert, Badge, Button, Card, Checkbox, Field, Input, Modal, Mono, Table, Td, Textarea } from '@/Components/ui';
import { formatDate } from '@/lib/format';

type Template = { key: string; channel: 'email' | 'sms'; subject: string | null; body: string; enabled: boolean; customised: boolean };
type Delivery = { id: number; user_id: number | null; template_key: string; channel: string; destination_masked: string; driver: string; status: string; error: string | null; created_at: string };

export default function Index({ templates, deliveries, drivers }: { templates: Template[]; deliveries: Delivery[]; drivers: { sms: string; email: string; notify_on_rejection: boolean } }) {
    const [editing, setEditing] = useState<Template | null>(null);
    const form = useForm({ key: '', channel: 'email', subject: '' as string | null, body: '', enabled: true });
    const open = (t: Template) => { form.clearErrors(); form.setData({ key: t.key, channel: t.channel, subject: t.subject, body: t.body, enabled: t.enabled }); setEditing(t); };
    const isOtp = editing?.key.startsWith('otp');
    return (
        <AdminLayout title="Notifications">
            <div className="mb-6 grid gap-4 sm:grid-cols-3">
                <Card><p className="text-xs text-ee-muted">Mobile OTP driver</p><p className="font-display text-lg">{drivers.sms}</p></Card>
                <Card><p className="text-xs text-ee-muted">Email driver</p><p className="font-display text-lg">{drivers.email}</p></Card>
                <Card><p className="text-xs text-ee-muted">Notify on rejection</p><p className="font-display text-lg">{drivers.notify_on_rejection ? 'Yes' : 'No'}</p></Card>
            </div>
            {(drivers.sms === 'log' || drivers.email === 'log') && <div className="mb-6"><Alert tone="amber">A log driver is active: messages are written to the application log, not delivered. Set up SMTP and WhatsApp/SMS under <a href="/admin/delivery" className="underline">OTP &amp; Email</a> before going live.</Alert></div>}
            <Card title="Templates">
                <p className="mb-3 text-xs text-ee-muted">Variables: <Mono>{'{{name}}'}</Mono> <Mono>{'{{code}}'}</Mono> <Mono>{'{{minutes}}'}</Mono> <Mono>{'{{reason}}'}</Mono> <Mono>{'{{amount}}'}</Mono> <Mono>{'{{app_name}}'}</Mono> <Mono>{'{{portal_url}}'}</Mono></p>
                <Table head={['Template', 'Channel', 'Content', 'Status', '']}>
                    {templates.map((t) => (
                        <tr key={`${t.key}-${t.channel}`}>
                            <Td mono>{t.key}</Td>
                            <Td><span className="inline-flex items-center gap-1">{t.channel === 'email' ? <Mail className="size-3.5" /> : <MessageSquare className="size-3.5" />}{t.channel}</span></Td>
                            <Td className="max-w-lg text-xs">{t.subject && <span className="block font-medium">{t.subject}</span>}<span className="line-clamp-2 text-ee-muted">{t.body}</span></Td>
                            <Td><Badge tone={t.enabled ? 'green' : 'neutral'}>{t.enabled ? 'On' : 'Off'}</Badge>{t.customised && <span className="block text-xs text-ee-faint">Customised</span>}</Td>
                            <Td><Button size="sm" variant="ghost" onClick={() => open(t)}>Edit</Button></Td>
                        </tr>
                    ))}
                </Table>
            </Card>
            <Card title="Recent deliveries" className="mt-6">
                <Table head={['When', 'Template', 'To', 'Driver', 'Status']}>
                    {deliveries.map((d) => (
                        <tr key={d.id}>
                            <Td className="whitespace-nowrap text-xs">{formatDate(d.created_at)}</Td>
                            <Td mono>{d.template_key} · {d.channel}</Td>
                            <Td mono>{d.destination_masked}</Td>
                            <Td>{d.driver}</Td>
                            <Td><Badge tone={d.status === 'sent' ? 'green' : d.status === 'failed' ? 'rose' : 'neutral'}>{d.status}</Badge>{d.error && <span className="block text-xs text-ee-rose">{d.error}</span>}</Td>
                        </tr>
                    ))}
                </Table>
            </Card>
            <Modal wide open={!!editing} onClose={() => setEditing(null)} title={`${editing?.key} · ${editing?.channel}`} footer={<><Button variant="ghost" onClick={() => setEditing(null)}>Cancel</Button><Button loading={form.processing} onClick={() => form.post('/admin/notifications', { preserveScroll: true, onSuccess: () => setEditing(null) })}>Save template</Button></>}>
                <div className="space-y-4">
                    {form.data.channel === 'email' && <Field label="Subject" htmlFor="ns" error={form.errors.subject}><Input id="ns" value={form.data.subject ?? ''} onChange={(e) => form.setData('subject', e.target.value)} /></Field>}
                    <Field label="Body" htmlFor="nb" error={form.errors.body} hint={form.data.channel === 'sms' ? `${form.data.body.length} characters. Keep SMS under 160 where possible, and match your DLT-registered template.` : undefined}><Textarea id="nb" rows={6} value={form.data.body} onChange={(e) => form.setData('body', e.target.value)} /></Field>
                    {!isOtp ? <Checkbox label="Enabled" checked={form.data.enabled} onChange={(v) => form.setData('enabled', v)} /> : <p className="text-xs text-ee-muted">OTP templates are always on and must include {'{{code}}'}.</p>}
                    {form.errors.enabled && <p className="text-xs text-ee-rose">{form.errors.enabled}</p>}
                </div>
            </Modal>
        </AdminLayout>
    );
}
