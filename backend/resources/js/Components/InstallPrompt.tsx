import { Download, PlusSquare, Share, Smartphone, X } from 'lucide-react';
import { useEffect, useState } from 'react';
import { Button, Modal, cx } from '@/Components/ui';
import { canPromptInstall, isIos, isStandalone, onInstallChange, promptInstall } from '@/lib/pwa';

const HIDE_KEY = 'ee-install-hidden-until';

/**
 * "Install the app" card. Android/Chrome: one tap with the browser's install prompt.
 * iPhone/iPad: a short guide (Share → Add to Home Screen), as Safari has no install button for websites.
 * Hidden inside the installed app and for 14 days after "Not now".
 */
export default function InstallPrompt({ compact = false, always = false }: { compact?: boolean; always?: boolean }) {
    const [, force] = useState(0);
    const [guide, setGuide] = useState(false);
    const [hidden, setHidden] = useState(true);
    useEffect(() => {
        setHidden(!always && Number(localStorage.getItem(HIDE_KEY) ?? 0) > Date.now());
        return onInstallChange(() => force((n) => n + 1));
    }, [always]);

    if (typeof window === 'undefined' || isStandalone()) return null;
    const ios = isIos();
    const android = canPromptInstall();
    if (!ios && !android) return null;
    if (hidden) return null;

    const install = async () => (ios ? setGuide(true) : promptInstall());
    const notNow = () => { localStorage.setItem(HIDE_KEY, String(Date.now() + 14 * 864e5)); setHidden(true); };

    return (
        <>
            {compact ? (
                <button type="button" onClick={install} className="flex w-full items-center justify-center gap-2 rounded-ee border border-ee-border px-3 py-2.5 text-sm text-ee-muted hover:border-ee-cyan/50 hover:text-ee-text">
                    <Smartphone className="size-4 text-ee-cyan" aria-hidden />Install the EagleEye app on this {ios ? 'iPhone' : 'phone'}
                </button>
            ) : (
                <div className={cx('mb-6 flex items-center gap-3 rounded-ee border border-ee-cyan/40 bg-ee-cyan/5 p-3 sm:p-4')} role="region" aria-label="Install the app">
                    <img src="/pwa/icon-192.png" alt="" className="size-11 shrink-0 rounded-xl" />
                    <div className="min-w-0 flex-1">
                        <p className="text-sm font-medium">Install the EagleEye app</p>
                        <p className="text-xs text-ee-muted">Opens full screen from your home screen, like any app.</p>
                    </div>
                    {!always && <button type="button" onClick={notNow} className="order-last p-1 text-ee-muted hover:text-ee-text" aria-label="Not now"><X className="size-4" /></button>}
                    <Button size="sm" onClick={install}><Download className="size-4" />Install</Button>
                </div>
            )}
            <Modal open={guide} onClose={() => setGuide(false)} title="Install on your iPhone" footer={<Button onClick={() => setGuide(false)}>Got it</Button>}>
                <ol className="space-y-4 text-sm">
                    <li className="flex items-start gap-3"><Step n={1} /><span>Open this page in <b>Safari</b>, then tap the <b>Share</b> button <Share className="inline size-4 align-text-bottom text-ee-cyan" aria-label="Share" /> at the bottom of the screen (at the top on iPad).</span></li>
                    <li className="flex items-start gap-3"><Step n={2} /><span>Scroll down and tap <b>Add to Home Screen</b> <PlusSquare className="inline size-4 align-text-bottom text-ee-cyan" aria-hidden />.</span></li>
                    <li className="flex items-start gap-3"><Step n={3} /><span>Tap <b>Add</b>. The EagleEye icon appears on your home screen; open it from there.</span></li>
                </ol>
                <p className="mt-4 text-xs text-ee-muted">You'll need to sign in once inside the app. In Chrome on iPhone, use the Share button in the address bar instead.</p>
            </Modal>
        </>
    );
}

function Step({ n }: { n: number }) {
    return <span className="flex size-6 shrink-0 items-center justify-center rounded-full bg-ee-cyan font-mono text-xs font-semibold text-ee-ink">{n}</span>;
}
