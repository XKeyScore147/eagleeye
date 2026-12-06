import { usePage } from '@inertiajs/react';
import { SharedProps } from '@/types';
import { useEffect, useState } from 'react';
import { Alert } from './ui';

export default function Flash() {
    const { flash, errors } = usePage<SharedProps>().props;
    const [visible, setVisible] = useState(true);
    useEffect(() => setVisible(true), [flash?.success, flash?.error, errors?.error]);
    if (!visible) return null;
    const error = flash?.error || errors?.error;
    if (!flash?.success && !error) return null;
    return (
        <div className="mb-4 space-y-2" onClick={() => setVisible(false)}>
            {flash?.success && <Alert tone="green">{flash.success}</Alert>}
            {error && <Alert tone="rose">{error}</Alert>}
        </div>
    );
}
