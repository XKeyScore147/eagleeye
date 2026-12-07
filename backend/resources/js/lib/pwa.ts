/** Installable app support: registers the service worker and keeps Android's install prompt for later. */
type InstallEvent = Event & { prompt: () => Promise<void>; userChoice: Promise<{ outcome: 'accepted' | 'dismissed' }> };

let deferred: InstallEvent | null = null;
const listeners = new Set<() => void>();
const notify = () => listeners.forEach((l) => l());

export function startPwa() {
    if (typeof window === 'undefined') return;
    window.addEventListener('beforeinstallprompt', (e) => {
        e.preventDefault(); // show our own button instead of the browser's mini bar
        deferred = e as InstallEvent;
        notify();
    });
    window.addEventListener('appinstalled', () => { deferred = null; notify(); });
    // Service workers need HTTPS (or localhost). On a plain-HTTP LAN address the app still works, it just can't be installed on Android.
    if ('serviceWorker' in navigator && window.isSecureContext) {
        window.addEventListener('load', () => navigator.serviceWorker.register('/sw.js').catch(() => undefined));
    }
}

export const isStandalone = () => typeof window !== 'undefined'
    && (window.matchMedia('(display-mode: standalone)').matches || (navigator as Navigator & { standalone?: boolean }).standalone === true);

export const isIos = () => typeof navigator !== 'undefined'
    && (/iPhone|iPad|iPod/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1));

export const canPromptInstall = () => deferred !== null;

export async function promptInstall(): Promise<boolean> {
    if (!deferred) return false;
    await deferred.prompt();
    const { outcome } = await deferred.userChoice;
    deferred = null;
    notify();
    return outcome === 'accepted';
}

export function onInstallChange(fn: () => void) {
    listeners.add(fn);
    return () => { listeners.delete(fn); };
}
