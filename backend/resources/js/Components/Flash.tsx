import { usePage } from '@inertiajs/react';
import { SharedProps } from '@/types';
import { useEffect, useState } from 'react';
import { Alert, CopyButton, Mono } from './ui';

export default function Flash() {
    const { flash, errors } = usePage<SharedProps>().props;
    const [visible, setVisible] = useState(true);
    useEffect(() => setVisible(true), [flash?.success, flash?.error, errors?.error]);
    const error = flash?.error || errors?.error;
    const pw = flash?.generated_password;
    if ((!visible || (!flash?.success && !error)) && !pw) return null;
    return (
        <div className="mb-4 space-y-2">
            {visible && (flash?.success || error) && (
                <div className="space-y-2" onClick={() => setVisible(false)}>
                    {flash?.success && <Alert tone="green">{flash.success}</Alert>}
                    {error && <Alert tone="rose">{error}</Alert>}
                </div>
            )}
            {/* Stays until the page changes: it is shown only once. */}
            {pw && (
                <Alert tone="amber" title="New password (shown only once)">
                    <span className="inline-flex flex-wrap items-center gap-2"><Mono className="text-base">{pw}</Mono><CopyButton value={pw} /></span>
                    <span className="mt-1 block text-xs">Send it to the person securely. They can change it in Account after signing in.</span>
                </Alert>
            )}
        </div>
    );
}
