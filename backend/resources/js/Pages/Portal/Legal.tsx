import { Head, Link } from '@inertiajs/react';
import { Wordmark } from '@/Components/Brand';

export default function Legal({ page }: { page: 'terms' | 'privacy' }) {
    return (
        <div className="mx-auto max-w-2xl px-4 py-10">
            <Head title={page === 'terms' ? 'Terms of use' : 'Privacy policy'} />
            <Link href="/"><Wordmark className="h-6" /></Link>
            <h1 className="mt-8 font-display text-2xl font-semibold">{page === 'terms' ? 'Terms of use' : 'Privacy policy'}</h1>
            <p className="mt-4 text-sm text-ee-muted">Placeholder. Publish the approved {page === 'terms' ? 'terms of use' : 'privacy policy'} text here and bump EAGLEEYE_{page === 'terms' ? 'TERMS' : 'PRIVACY'}_VERSION so users accept the new version.</p>
        </div>
    );
}
