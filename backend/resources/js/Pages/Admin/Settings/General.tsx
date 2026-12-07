import { useForm } from '@inertiajs/react';
import AdminLayout from '@/Layouts/AdminLayout';
import SettingsTabs from '@/Components/SettingsTabs';
import { Button, Card, Checkbox, Field, Input, Textarea } from '@/Components/ui';

type Settings = { registrations_open: boolean; registrations_closed_message: string; customer_notice: string; support_email: string; support_phone: string };

export default function General({ settings }: { settings: Settings }) {
    const form = useForm(settings);
    const d = form.data;
    return (
        <AdminLayout title="Settings">
            <SettingsTabs />
            <form className="space-y-6" onSubmit={(e) => { e.preventDefault(); form.post('/admin/settings/general', { preserveScroll: true }); }}>
                <Card title="Sign-ups">
                    <Checkbox id="reg" label="Allow new customers to sign up in the app" checked={d.registrations_open} onChange={(v) => form.setData('registrations_open', v)} />
                    <div className="mt-4">
                        <Field label="Message when sign-ups are closed" htmlFor="closed" error={form.errors.registrations_closed_message}>
                            <Input id="closed" value={d.registrations_closed_message} onChange={(e) => form.setData('registrations_closed_message', e.target.value)} />
                        </Field>
                    </div>
                    <p className="mt-3 text-xs text-ee-muted">You can still create customers yourself under Users → Add customer.</p>
                </Card>
                <Card title="Notice to customers">
                    <Field label="Shown at the top of the app and web portal home (leave empty for none)" htmlFor="notice" error={form.errors.customer_notice}>
                        <Textarea id="notice" rows={3} value={d.customer_notice} onChange={(e) => form.setData('customer_notice', e.target.value)} placeholder="e.g. Vehicle checks are slow today; results may take a few minutes." />
                    </Field>
                </Card>
                <Card title="Support contact">
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field label="Support email" htmlFor="se" error={form.errors.support_email}><Input id="se" type="email" value={d.support_email} onChange={(e) => form.setData('support_email', e.target.value)} /></Field>
                        <Field label="Support phone / WhatsApp" htmlFor="sp" error={form.errors.support_phone}><Input id="sp" inputMode="tel" value={d.support_phone} onChange={(e) => form.setData('support_phone', e.target.value)} /></Field>
                    </div>
                    <p className="mt-3 text-xs text-ee-muted">Shown to customers in the app's Account screen and the portal.</p>
                </Card>
                <div className="flex justify-end"><Button type="submit" loading={form.processing}>Save settings</Button></div>
            </form>
        </AdminLayout>
    );
}
