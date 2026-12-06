import { Link } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import { useEffect, useState } from 'react';
import PortalLayout from '@/Layouts/PortalLayout';
import ResultView from '@/Components/ResultView';
import ScanPanel from '@/Components/ScanPanel';
import { LinkButton } from '@/Components/ui';
import { api } from '@/lib/api';
import { Run } from '@/types';

/** Reopens a saved result. Pending runs are polled by reference, so closing the tab loses nothing. */
export default function Result({ run: initial }: { run: Run }) {
    const [run, setRun] = useState(initial);
    useEffect(() => {
        if (run.poll_after_ms === null) return;
        const t = setTimeout(async () => {
            try { setRun((await api.get(`/runs/${run.reference}`)).data.data); } catch { setRun({ ...run }); }
        }, run.poll_after_ms);
        return () => clearTimeout(t);
    }, [run]);

    return (
        <PortalLayout title={`${run.check.name} result`}>
            <Link href="/activity" className="mb-4 inline-flex items-center gap-1 text-sm text-ee-muted hover:text-ee-cyan"><ArrowLeft className="size-4" />Activity</Link>
            <div className="mx-auto max-w-2xl space-y-4">
                {run.poll_after_ms !== null ? <ScanPanel stage="waiting" checkName={run.check.name} /> : <ResultView run={run} />}
                <LinkButton href={`/checks/${run.check.slug}`} variant="secondary">Run {run.check.name} again</LinkButton>
            </div>
        </PortalLayout>
    );
}
