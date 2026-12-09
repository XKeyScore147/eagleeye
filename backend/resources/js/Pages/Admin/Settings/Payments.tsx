import { router, useForm, usePage } from '@inertiajs/react';
import { CreditCard, QrCode, Webhook } from 'lucide-react';
import AdminLayout from '@/Layouts/AdminLayout';
import SettingsTabs from '@/Components/SettingsTabs';
import { Alert, Badge, Button, Card, CopyButton, Field, Input, Mono, Select, Table, Td, statusTone } from '@/Components/ui';
import { formatDate } from '@/lib/format';

type Roxmint = { mode: 'fake' | 'live'; api_secret_set: boolean; webhook_secret_set: boolean; return_url: string; webhook_url: string; ready: boolean; problem: string | null };
type Settings = {
    provider: 'razorpay' | 'roxmint'; roxmint: Roxmint;
    mode: 'fake' | 'live'; key_id: string; min_rupees: number; max_rupees: number; presets_rupees: string; pending_expiry_hours: number;
    saved_secrets: string[]; secrets_from_env: string[]; webhook_url: string;
};
type Event = { id: number; provider?: string; merchant_reference?: string | null; source: string; event_type: string; status: string; result: string | null; razorpay_order_id: string | null; razorpay_payment_id: string | null; created_at: string };

const LABEL: Record<string, string> = { key_secret: 'Key secret', webhook_secret: 'Webhook secret' };
const EVENTS = ['payment.captured', 'payment.failed', 'order.paid', 'refund.processed', 'payment.dispute.created', 'payment.dispute.won', 'payment.dispute.lost'];

export default function Payments({ settings, events }: { settings: Settings; events: Event[] }) {
    const { errors: pageErrors } = usePage<{ errors: Record<string, string> }>().props;
    const { saved_secrets, secrets_from_env, webhook_url, roxmint, ...values } = settings;
    const form = useForm({ ...values, secrets: { key_secret: '', webhook_secret: '' } as Record<string, string>, clear: [] as string[] });
    const d = form.data;
    const e = form.errors as Record<string, string | undefined>;
    const live = d.mode === 'live';
    const isLiveKey = d.key_id.startsWith('rzp_live_');

    const secret = (name: string, hint: string) => {
        const saved = saved_secrets.includes(name) && !d.clear.includes(name);
        const env = secrets_from_env.includes(name) && !saved;
        return (
            <Field label={LABEL[name]} htmlFor={name} error={e[`secrets.${name}`]} hint={saved ? 'Saved and encrypted. Leave blank to keep it.' : env ? 'Currently taken from the server .env. Enter one here to override it.' : hint}>
                <div className="flex gap-2">
                    <Input id={name} type="password" autoComplete="new-password" placeholder={saved ? '•••••••• (saved)' : env ? '•••••••• (from .env)' : ''} value={d.secrets[name]} onChange={(ev) => form.setData('secrets', { ...d.secrets, [name]: ev.target.value })} />
                    {saved && <Button type="button" variant="ghost" size="sm" onClick={() => form.setData('clear', [...d.clear, name])}>Remove</Button>}
                </div>
            </Field>
        );
    };

    return (
        <AdminLayout title="Settings">
            <SettingsTabs />
            <form className="space-y-6" onSubmit={(ev) => { ev.preventDefault(); form.post('/admin/settings/payments', { preserveScroll: true, onSuccess: () => form.setData({ ...form.data, secrets: { key_secret: '', webhook_secret: '' }, clear: [] }) }); }}>
                <Card title="Payment gateway for new recharges">
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field label="Customers pay with" htmlFor="provider" error={e.provider} hint="Recharges already started keep their own gateway and are still confirmed and reconciled.">
                            <Select id="provider" value={d.provider} onChange={(ev) => form.setData('provider', ev.target.value as Settings['provider'])}>
                                <option value="razorpay">Razorpay (cards, UPI, netbanking)</option>
                                <option value="roxmint" disabled={!roxmint.ready && d.provider !== 'roxmint'}>Roxmint (hosted UPI){roxmint.ready ? '' : ' — not configured'}</option>
                            </Select>
                        </Field>
                    </div>
                </Card>

                <Card title={<span className="inline-flex items-center gap-2"><QrCode className="size-4" />Roxmint UPI</span>}>
                    <div className="flex flex-wrap gap-2 text-sm">
                        <Badge tone={roxmint.mode === 'live' ? 'green' : 'amber'}>{roxmint.mode === 'live' ? 'Live API' : 'Simulator'}</Badge>
                        <Badge tone={roxmint.api_secret_set ? 'green' : 'neutral'}>API secret {roxmint.api_secret_set ? 'set' : 'not set'}</Badge>
                        <Badge tone={roxmint.webhook_secret_set ? 'green' : 'neutral'}>Webhook secret {roxmint.webhook_secret_set ? 'set' : 'not set'}</Badge>
                    </div>
                    {roxmint.problem && <div className="mt-3"><Alert tone="amber">{roxmint.problem}</Alert></div>}
                    <p className="mt-3 text-sm text-ee-muted">Roxmint secrets are kept in the server <Mono>.env</Mono> only (<Mono>ROXMINT_MODE</Mono>, <Mono>ROXMINT_API_SECRET</Mono>, <Mono>ROXMINT_WEBHOOK_SECRET</Mono>, <Mono>ROXMINT_RETURN_URL</Mono>). In the Roxmint dashboard:</p>
                    <ol className="mt-3 list-decimal space-y-2 pl-5 text-sm">
                        <li>Collection webhook URL: <span className="inline-flex flex-wrap items-center gap-2"><Mono className="break-all">{roxmint.webhook_url}</Mono><CopyButton value={roxmint.webhook_url} /></span></li>
                        <li>Return URL: <span className="inline-flex flex-wrap items-center gap-2"><Mono className="break-all">{roxmint.return_url}</Mono><CopyButton value={roxmint.return_url} /></span></li>
                        <li>Keep <b>same-amount auto-credit</b> turned <b>off</b>. EagleEye matches each payment by its own merchant reference.</li>
                    </ol>
                </Card>

                {!live && d.provider === 'razorpay' && <Alert tone="amber" title="Simulator mode">Recharges use a built-in simulator: no money moves. Choose Razorpay and add your keys to take real (or Razorpay test-mode) payments.</Alert>}
                {live && isLiveKey && <Alert tone="rose" title="Live keys">Payments are real. Test with a small amount first.</Alert>}

                <Card title={<span className="inline-flex items-center gap-2"><CreditCard className="size-4" />Razorpay</span>}>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field label="Payments" htmlFor="mode" error={e.mode}>
                            <Select id="mode" value={d.mode} onChange={(ev) => form.setData('mode', ev.target.value as Settings['mode'])}>
                                <option value="live">Razorpay (your keys)</option>
                                <option value="fake">Simulator (no real payments)</option>
                            </Select>
                        </Field>
                        <Field label="Key ID" htmlFor="key_id" error={e.key_id} hint="Razorpay Dashboard → Account & Settings → API Keys. rzp_test_… = test mode, rzp_live_… = real money.">
                            <Input id="key_id" value={d.key_id} onChange={(ev) => form.setData('key_id', ev.target.value.trim())} placeholder="rzp_test_…" />
                        </Field>
                        {secret('key_secret', 'Shown once when you generate the key. Stored encrypted.')}
                        {secret('webhook_secret', 'The secret you type when creating the webhook below. Stored encrypted.')}
                    </div>
                </Card>

                <Card title={<span className="inline-flex items-center gap-2"><Webhook className="size-4" />Webhook</span>}>
                    <p className="text-sm text-ee-muted">Webhooks credit the wallet even if the customer closes the browser before returning. In Razorpay Dashboard → Account & Settings → Webhooks → <b>Add new webhook</b>:</p>
                    <ol className="mt-3 list-decimal space-y-2 pl-5 text-sm">
                        <li>Webhook URL: <span className="inline-flex flex-wrap items-center gap-2"><Mono className="break-all">{webhook_url}</Mono><CopyButton value={webhook_url} /></span>
                            {/localhost|127\.0\.0\.1|192\.168\.|10\.\d/.test(webhook_url) && <span className="mt-1 block text-xs text-ee-amber">This address is only reachable on your network, so Razorpay cannot call it. Webhooks will work once the site is on a public https domain (set APP_URL).</span>}</li>
                        <li>Secret: any long random text. Enter the same text in <b>Webhook secret</b> above.</li>
                        <li>Active events: <span className="mt-1 flex flex-wrap gap-1">{EVENTS.map((x) => <Mono key={x}>{x}</Mono>)}</span></li>
                    </ol>
                </Card>

                <Card title="Recharge amounts">
                    <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        <Field label="Minimum (₹)" htmlFor="min" error={e.min_rupees}><Input id="min" inputMode="decimal" value={d.min_rupees} onChange={(ev) => form.setData('min_rupees', ev.target.value as unknown as number)} /></Field>
                        <Field label="Maximum (₹)" htmlFor="max" error={e.max_rupees}><Input id="max" inputMode="decimal" value={d.max_rupees} onChange={(ev) => form.setData('max_rupees', ev.target.value as unknown as number)} /></Field>
                        <Field label="Quick amounts (₹)" htmlFor="presets" error={e.presets_rupees} hint="Buttons on the recharge page"><Input id="presets" value={d.presets_rupees} onChange={(ev) => form.setData('presets_rupees', ev.target.value)} /></Field>
                        <Field label="Unpaid orders expire after (hours)" htmlFor="exp" error={e.pending_expiry_hours}><Input id="exp" inputMode="numeric" value={d.pending_expiry_hours} onChange={(ev) => form.setData('pending_expiry_hours', ev.target.value as unknown as number)} /></Field>
                    </div>
                </Card>

                <div className="flex flex-wrap items-center justify-end gap-3">
                    {pageErrors.test && <p className="mr-auto text-sm text-ee-rose" role="alert">{pageErrors.test}</p>}
                    <Button type="button" variant="secondary" onClick={() => router.post('/admin/settings/payments/test', {}, { preserveScroll: true })}>Test saved keys</Button>
                    <Button type="submit" loading={form.processing}>Save settings</Button>
                </div>
            </form>

            <Card title="Recent payment events" className="mt-6">
                <Table head={['When', 'Source', 'Event', 'Order / payment', 'Status']} empty={events.length === 0 ? <p className="p-4 text-sm text-ee-muted">No events yet. They appear here as payments and webhooks arrive.</p> : undefined}>
                    {events.map((ev) => (
                        <tr key={ev.id}>
                            <Td className="whitespace-nowrap text-ee-muted">{formatDate(ev.created_at)}</Td>
                            <Td>{ev.source}</Td>
                            <Td mono>{ev.event_type}</Td>
                            <Td mono className="text-xs">{ev.provider === 'roxmint' ? <>{ev.merchant_reference ?? '—'}<br /><span className="text-ee-faint">Roxmint</span></> : <>{ev.razorpay_order_id ?? '—'}<br />{ev.razorpay_payment_id ?? ''}</>}</Td>
                            <Td><Badge tone={statusTone(ev.status)}>{ev.status}</Badge>{ev.result && <span className="ml-2 text-xs text-ee-muted">{ev.result}</span>}</Td>
                        </tr>
                    ))}
                </Table>
            </Card>
        </AdminLayout>
    );
}
