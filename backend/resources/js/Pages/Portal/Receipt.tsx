import { Printer } from 'lucide-react';
import PortalLayout from '@/Layouts/PortalLayout';
import { Wordmark } from '@/Components/Brand';
import { Button, Mono } from '@/Components/ui';
import { formatDate } from '@/lib/format';

export default function Receipt({ receipt }: { receipt: { number: string; name: string; email: string; amount: string; payment_reference: string; order_reference: string; method?: string; utr?: string | null; paid_at: string } }) {
    return (
        <PortalLayout title={`Receipt ${receipt.number}`}>
            <div className="mx-auto max-w-xl rounded-ee border border-ee-border bg-ee-surface p-8 print:border-0 print:bg-white print:text-black">
                <div className="flex items-start justify-between">
                    <Wordmark className="h-6" />
                    <Button variant="ghost" size="sm" onClick={() => window.print()} className="print:hidden"><Printer className="size-4" />Print</Button>
                </div>
                <h1 className="mt-6 font-display text-xl font-semibold">Payment receipt</h1>
                <dl className="mt-4 space-y-2 text-sm">
                    {[
                        ['Receipt number', <Mono key="r">{receipt.number}</Mono>],
                        ['Issued to', `${receipt.name} (${receipt.email})`],
                        ['Description', 'EagleEye prepaid wallet credit'],
                        ['Amount', <span key="a" className="font-display text-lg font-semibold">{receipt.amount}</span>],
                        ['Paid on', formatDate(receipt.paid_at)],
                        ['Paid with', receipt.method ?? 'Razorpay'],
                        ['Payment reference', <Mono key="p">{receipt.payment_reference}</Mono>],
                        ['Order reference', <Mono key="o">{receipt.order_reference}</Mono>],
                        ...(receipt.utr ? [['UPI reference (UTR)', <Mono key="u">{receipt.utr}</Mono>]] : []),
                    ].map(([k, v], i) => (
                        <div key={i} className="flex justify-between gap-4 border-b border-ee-border/60 py-2"><dt className="text-ee-muted">{k}</dt><dd className="text-right">{v}</dd></div>
                    ))}
                </dl>
            </div>
        </PortalLayout>
    );
}
