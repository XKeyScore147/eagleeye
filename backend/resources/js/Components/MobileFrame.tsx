import { ReactNode } from 'react';

/** Approximate phone viewport (390×780) used by the API builder's live preview. */
export default function MobileFrame({ children, title }: { children: ReactNode; title?: string }) {
    return (
        <div className="mx-auto w-[300px] rounded-[2.2rem] border-2 border-ee-border-strong bg-black p-2.5 shadow-2xl" aria-label="Mobile preview">
            <div className="flex h-[600px] flex-col overflow-hidden rounded-[1.7rem] bg-ee-bg">
                <div className="flex items-center justify-between px-5 pt-3 pb-2 text-[10px] text-ee-muted">
                    <span>9:41</span>
                    <span className="h-4 w-20 rounded-full bg-black" />
                    <span>5G ▮</span>
                </div>
                {title && <div className="border-b border-ee-border px-4 pb-2 font-display text-sm font-semibold">{title}</div>}
                <div className="flex-1 overflow-y-auto px-4 py-3 text-[13px]">{children}</div>
            </div>
        </div>
    );
}
