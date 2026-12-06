import { EagleMark } from './Brand';

/**
 * Shown only while a request is in flight. The message reflects the real request state
 * (submitting → waiting for provider); there is no fake progress percentage.
 */
export default function ScanPanel({ stage, checkName }: { stage: 'submitting' | 'waiting'; checkName: string }) {
    return (
        <div className="relative overflow-hidden rounded-ee border border-ee-cyan/40 bg-ee-surface p-6 text-center" role="status" aria-live="polite">
            <div className="ee-grid-bg absolute inset-0" aria-hidden />
            <div className="ee-scan-line pointer-events-none absolute inset-x-0 top-0 h-full bg-gradient-to-b from-transparent via-ee-cyan/15 to-transparent" aria-hidden />
            <div className="relative flex flex-col items-center gap-3">
                <EagleMark className="size-12" />
                <p className="font-display text-lg font-semibold">{stage === 'submitting' ? 'Securing your request…' : `Checking with the ${checkName} source…`}</p>
                <p className="text-sm text-ee-muted">
                    {stage === 'submitting' ? 'Reserving the price in your wallet.' : 'You can leave this page. The result will be saved in Activity.'}
                </p>
            </div>
        </div>
    );
}
