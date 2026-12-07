import { Link } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import AdminLayout from '@/Layouts/AdminLayout';
import ResultView from '@/Components/ResultView';
import { Badge, Card, Mono, Table, Td } from '@/Components/ui';
import { diagnosticText, formatDate } from '@/lib/format';
import { Run } from '@/types';

type Attempt = { environment: string; method: string; host: string; http_status: number | null; transport_error: string | null; duration_ms: number | null; mapped_outcome: string | null; diagnostic: unknown; at: string };
type AdminRun = Run & {
    user: { id: number; name: string; email: string }; client: string | null; purpose: string | null; consent_version: string | null;
    reservation: { status: string; amount: string; release_reason: string | null; settlement_reference: string | null } | null;
    attempts: Attempt[];
};

export default function Show({ run }: { run: AdminRun }) {
    return (
        <AdminLayout title={run.reference}>
            <Link href="/admin/activity" className="mb-4 inline-flex items-center gap-1 text-sm text-ee-muted hover:text-ee-cyan"><ArrowLeft className="size-4" />Activity</Link>
            <div className="grid grid-cols-1 gap-6 xl:grid-cols-[minmax(0,1fr)_380px]">
                <div className="space-y-6">
                    <Card title="Result as the user sees it"><ResultView run={run} admin /></Card>
                    <Card title="Provider attempts">
                        <p className="mb-3 text-xs text-ee-muted">Attempts are never retried automatically when the outcome is ambiguous. Each attempt is listed exactly as recorded.</p>
                        <Table head={['When', 'Env', 'Request', 'HTTP', 'Time', 'Mapped', 'Diagnostic']}>
                            {run.attempts.map((a, i) => (
                                <tr key={i}>
                                    <Td className="whitespace-nowrap text-xs">{formatDate(a.at)}</Td>
                                    <Td>{a.environment}</Td>
                                    <Td mono>{a.method} {a.host}</Td>
                                    <Td>{a.http_status ?? <span className="text-ee-rose">{a.transport_error ?? '—'}</span>}</Td>
                                    <Td>{a.duration_ms != null ? `${a.duration_ms} ms` : '—'}</Td>
                                    <Td>{a.mapped_outcome ?? '—'}</Td>
                                    <Td className="text-xs">{diagnosticText(a.diagnostic) || '—'}</Td>
                                </tr>
                            ))}
                        </Table>
                    </Card>
                </div>
                <aside className="space-y-6">
                    <Card title="Details">
                        <dl className="space-y-3 text-sm">
                            <Row label="User"><Link href={`/admin/users/${run.user.id}`} className="text-ee-cyan hover:underline">{run.user.name}</Link><span className="block text-xs text-ee-muted">{run.user.email}</span></Row>
                            <Row label="Check">{run.check.name}{run.check.version != null && <span className="text-ee-muted"> · v{run.check.version}</span>}</Row>
                            <Row label="Status"><Badge tone={run.status === 'completed' ? 'green' : run.status === 'failed' ? 'rose' : 'amber'}>{run.status}</Badge></Row>
                            <Row label="Price">{run.price.formatted}</Row>
                            <Row label="Charged">{run.charged.formatted}</Row>
                            {run.failure && <Row label="Failure"><Mono>{run.failure.code}</Mono><span className="block text-xs text-ee-muted">{run.failure.message}</span></Row>}
                            {run.provider_reference && <Row label="Provider reference"><Mono>{run.provider_reference}</Mono></Row>}
                            <Row label="Channel">{run.client ?? '—'}</Row>
                            {run.purpose && <Row label="Purpose">{run.purpose}</Row>}
                            {run.consent_version && <Row label="Consent">Version {run.consent_version}</Row>}
                            <Row label="Started">{formatDate(run.created_at)}</Row>
                            {run.completed_at && <Row label="Completed">{formatDate(run.completed_at)}</Row>}
                        </dl>
                    </Card>
                    {run.reservation && (
                        <Card title="Wallet reservation">
                            <dl className="space-y-3 text-sm">
                                <Row label="Amount">{run.reservation.amount}</Row>
                                <Row label="State"><Badge tone={run.reservation.status === 'settled' ? 'green' : run.reservation.status === 'released' ? 'neutral' : 'amber'}>{run.reservation.status}</Badge></Row>
                                {run.reservation.release_reason && <Row label="Release reason">{run.reservation.release_reason}</Row>}
                                {run.reservation.settlement_reference && <Row label="Settlement reference"><Mono>{run.reservation.settlement_reference}</Mono></Row>}
                            </dl>
                        </Card>
                    )}
                    <Card title="Inputs">
                        <dl className="space-y-2 text-sm">{run.inputs.map((i) => <Row key={i.key} label={i.label}><Mono>{i.value}</Mono></Row>)}</dl>
                    </Card>
                </aside>
            </div>
        </AdminLayout>
    );
}
const Row = ({ label, children }: { label: string; children: React.ReactNode }) => <div className="grid grid-cols-[120px_minmax(0,1fr)] gap-2"><dt className="text-ee-muted">{label}</dt><dd>{children}</dd></div>;
