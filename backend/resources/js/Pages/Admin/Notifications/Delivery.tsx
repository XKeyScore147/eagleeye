import { useForm, usePage } from '@inertiajs/react';
import { Mail, MessageCircle } from 'lucide-react';
import AdminLayout from '@/Layouts/AdminLayout';
import SettingsTabs from '@/Components/SettingsTabs';
import { Alert, Badge, Button, Card, Field, Input, Mono, Select, Textarea } from '@/Components/ui';

type Settings = {
    email_driver: 'log' | 'env' | 'smtp';
    smtp_host: string; smtp_port: number | string; smtp_encryption: string; smtp_username: string; from_address: string; from_name: string;
    mobile_driver: 'log' | 'whatsapp_cloud' | 'whatsapp_http' | 'sms_http';
    whatsapp_phone_number_id: string; whatsapp_template: string; whatsapp_language: string; whatsapp_api_version: string;
    http_url: string; http_method: string; http_auth_header: string; http_body_template: string;
    saved_secrets: string[];
};

const SECRET_LABEL: Record<string, string> = { smtp_password: 'SMTP password', whatsapp_token: 'WhatsApp access token', http_auth_value: 'API key / auth value' };

export default function Delivery({ settings }: { settings: Settings }) {
    const { errors: pageErrors } = usePage<{ errors: Record<string, string> }>().props;
    const { saved_secrets, ...values } = settings;
    const form = useForm({ ...values, secrets: { smtp_password: '', whatsapp_token: '', http_auth_value: '' } as Record<string, string>, clear: [] as string[] });
    const testEmail = useForm({ channel: 'email', to: '' });
    const testMobile = useForm({ channel: 'mobile', to: '' });
    const d = form.data;
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    const set = <K extends keyof typeof d>(k: K, v: (typeof d)[K]) => form.setData(k as any, v as any);
    const e = form.errors as Record<string, string | undefined>;

    const secret = (name: string, hint?: string) => {
        const saved = saved_secrets.includes(name) && !d.clear.includes(name);
        return (
            <Field label={SECRET_LABEL[name]} htmlFor={name} error={e[`secrets.${name}`]} hint={hint ?? (saved ? 'Saved and encrypted. Leave blank to keep it.' : 'Stored encrypted; never shown again.')}>
                <div className="flex gap-2">
                    <Input id={name} type="password" autoComplete="new-password" placeholder={saved ? '•••••••• (saved)' : ''} value={d.secrets[name]} onChange={(ev) => set('secrets', { ...d.secrets, [name]: ev.target.value })} />
                    {saved && <Button type="button" variant="ghost" size="sm" onClick={() => set('clear', [...d.clear, name])}>Remove</Button>}
                </div>
            </Field>
        );
    };

    const save = (ev: React.FormEvent) => { ev.preventDefault(); form.post('/admin/delivery', { preserveScroll: true, onSuccess: () => form.setData({ ...form.data, secrets: { smtp_password: '', whatsapp_token: '', http_auth_value: '' }, clear: [] }) }); };
    const isWa = d.mobile_driver === 'whatsapp_cloud';
    const isHttp = d.mobile_driver === 'whatsapp_http' || d.mobile_driver === 'sms_http';

    return (
        <AdminLayout title="Settings">
            <SettingsTabs />
            <form onSubmit={save} className="space-y-6">
                {(d.email_driver === 'log' || d.mobile_driver === 'log') && (
                    <Alert tone="amber" title="Some messages are not delivered yet">
                        With <b>Log only</b>, codes are written to the server log instead of being sent. Choose SMTP and WhatsApp (or SMS) before real customers sign up.
                    </Alert>
                )}

                <Card title={<span className="inline-flex items-center gap-2"><Mail className="size-4" />Email (email OTPs and notices)</span>}>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field label="Send email with" htmlFor="email_driver" error={e.email_driver}>
                            <Select id="email_driver" value={d.email_driver} onChange={(ev) => set('email_driver', ev.target.value as Settings['email_driver'])}>
                                <option value="smtp">SMTP server (below)</option>
                                <option value="env">Server .env mailer</option>
                                <option value="log">Log only (development)</option>
                            </Select>
                        </Field>
                        {d.email_driver === 'smtp' && <>
                            <Field label="SMTP host" htmlFor="smtp_host" error={e.smtp_host} hint="e.g. smtp.gmail.com, smtp.zoho.in, email-smtp.ap-south-1.amazonaws.com"><Input id="smtp_host" value={d.smtp_host} onChange={(ev) => set('smtp_host', ev.target.value)} /></Field>
                            <Field label="Port" htmlFor="smtp_port" error={e.smtp_port}><Input id="smtp_port" inputMode="numeric" value={d.smtp_port} onChange={(ev) => set('smtp_port', ev.target.value)} /></Field>
                            <Field label="Security" htmlFor="smtp_encryption" error={e.smtp_encryption} hint="TLS for port 587, SSL for port 465">
                                <Select id="smtp_encryption" value={d.smtp_encryption} onChange={(ev) => set('smtp_encryption', ev.target.value)}>
                                    <option value="tls">TLS (STARTTLS)</option><option value="ssl">SSL</option><option value="none">None</option>
                                </Select>
                            </Field>
                            <Field label="Username" htmlFor="smtp_username" error={e.smtp_username}><Input id="smtp_username" autoComplete="off" value={d.smtp_username} onChange={(ev) => set('smtp_username', ev.target.value)} /></Field>
                            {secret('smtp_password', saved_secrets.includes('smtp_password') ? undefined : 'For Gmail, use an App Password, not your normal password.')}
                            <Field label="From address" htmlFor="from_address" error={e.from_address}><Input id="from_address" type="email" value={d.from_address} onChange={(ev) => set('from_address', ev.target.value)} /></Field>
                            <Field label="From name" htmlFor="from_name" error={e.from_name}><Input id="from_name" value={d.from_name} onChange={(ev) => set('from_name', ev.target.value)} /></Field>
                        </>}
                    </div>
                </Card>

                <Card title={<span className="inline-flex items-center gap-2"><MessageCircle className="size-4" />Mobile OTP (WhatsApp or SMS)</span>}>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field label="Send mobile codes with" htmlFor="mobile_driver" error={e.mobile_driver}>
                            <Select id="mobile_driver" value={d.mobile_driver} onChange={(ev) => set('mobile_driver', ev.target.value as Settings['mobile_driver'])}>
                                <option value="whatsapp_cloud">WhatsApp Cloud API (Meta)</option>
                                <option value="whatsapp_http">WhatsApp provider API (Interakt, Gupshup, AiSensy, Wati…)</option>
                                <option value="sms_http">SMS gateway API (MSG91, Fast2SMS, Twilio…)</option>
                                <option value="log">Log only (development)</option>
                            </Select>
                        </Field>
                        {isWa && <>
                            <Field label="Phone number ID" htmlFor="wa_id" error={e.whatsapp_phone_number_id} hint="WhatsApp Manager → API Setup. A number, not the phone number itself."><Input id="wa_id" inputMode="numeric" value={d.whatsapp_phone_number_id} onChange={(ev) => set('whatsapp_phone_number_id', ev.target.value)} /></Field>
                            {secret('whatsapp_token', saved_secrets.includes('whatsapp_token') ? undefined : 'Use a permanent System User token with whatsapp_business_messaging.')}
                            <Field label="OTP template name" htmlFor="wa_tpl" error={e.whatsapp_template} hint="An approved Authentication template; its code is {{1}} with a Copy code button."><Input id="wa_tpl" value={d.whatsapp_template} onChange={(ev) => set('whatsapp_template', ev.target.value)} placeholder="eagleeye_otp" /></Field>
                            <Field label="Template language" htmlFor="wa_lang" error={e.whatsapp_language} hint="As approved, e.g. en, en_US, hi"><Input id="wa_lang" value={d.whatsapp_language} onChange={(ev) => set('whatsapp_language', ev.target.value)} /></Field>
                            <Field label="Graph API version" htmlFor="wa_ver" error={e.whatsapp_api_version}><Input id="wa_ver" value={d.whatsapp_api_version} onChange={(ev) => set('whatsapp_api_version', ev.target.value)} /></Field>
                        </>}
                        {isHttp && <>
                            <Field label="API URL" htmlFor="http_url" error={e.http_url} hint="Must start with https://"><Input id="http_url" value={d.http_url} onChange={(ev) => set('http_url', ev.target.value)} /></Field>
                            <Field label="Method" htmlFor="http_method" error={e.http_method}>
                                <Select id="http_method" value={d.http_method} onChange={(ev) => set('http_method', ev.target.value)}><option>POST</option><option>PUT</option><option>GET</option></Select>
                            </Field>
                            <Field label="Auth header name" htmlFor="http_auth_header" error={e.http_auth_header} hint="e.g. Authorization, authkey, x-api-key"><Input id="http_auth_header" value={d.http_auth_header} onChange={(ev) => set('http_auth_header', ev.target.value)} /></Field>
                            {secret('http_auth_value', saved_secrets.includes('http_auth_value') ? undefined : 'The full header value, e.g. "Bearer abc…" or "Basic …".')}
                            <div className="sm:col-span-2">
                                <Field label="JSON body" htmlFor="http_body" error={e.http_body_template} hint={<>Placeholders: <Mono>{'{{to}}'}</Mono> (+919876543210) <Mono>{'{{to_digits}}'}</Mono> (919876543210) <Mono>{'{{code}}'}</Mono> <Mono>{'{{message}}'}</Mono> (the full text from Notifications).</>}>
                                    <Textarea id="http_body" rows={5} className="font-mono text-xs" value={d.http_body_template} onChange={(ev) => set('http_body_template', ev.target.value)} />
                                </Field>
                            </div>
                        </>}
                    </div>
                    {isWa && <p className="mt-3 text-xs text-ee-muted">Account notices (approved, more info needed…) go as plain WhatsApp text, which WhatsApp delivers only within 24 hours of the person messaging you. OTPs always use the template.</p>}
                </Card>

                <div className="flex justify-end"><Button type="submit" loading={form.processing}>Save settings</Button></div>
            </form>

            <Card title="Send a test" className="mt-6">
                <p className="mb-4 text-sm text-ee-muted">Uses the <b>saved</b> settings. Save first if you changed anything.</p>
                <div className="grid gap-4 sm:grid-cols-2">
                    <form onSubmit={(ev) => { ev.preventDefault(); testEmail.post('/admin/delivery/test', { preserveScroll: true }); }} className="space-y-2">
                        <Field label="Test email to" htmlFor="te" error={testEmail.errors.to ?? pageErrors.test_email}><Input id="te" type="email" value={testEmail.data.to} onChange={(ev) => testEmail.setData('to', ev.target.value)} /></Field>
                        <Button type="submit" variant="secondary" loading={testEmail.processing}>Send test email</Button>
                    </form>
                    <form onSubmit={(ev) => { ev.preventDefault(); testMobile.post('/admin/delivery/test', { preserveScroll: true }); }} className="space-y-2">
                        <Field label="Test OTP to mobile" htmlFor="tm" error={testMobile.errors.to ?? pageErrors.test_mobile} hint="With country code, e.g. +919876543210. Sends code 123456."><Input id="tm" inputMode="tel" value={testMobile.data.to} onChange={(ev) => testMobile.setData('to', ev.target.value)} /></Field>
                        <Button type="submit" variant="secondary" loading={testMobile.processing}>Send test OTP</Button>
                    </form>
                </div>
                <p className="mt-4 text-xs text-ee-muted">Every message and its result also appear under Notifications → Recent deliveries. <Badge tone="neutral" icon={false}>Super admin only</Badge></p>
            </Card>
        </AdminLayout>
    );
}
