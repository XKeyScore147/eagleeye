export type Money = { paise: number; formatted: string };

export type FormField = {
    key: string;
    label: string;
    type: 'text' | 'number_text' | 'date' | 'dropdown' | 'checkbox';
    required?: boolean;
    hint?: string;
    placeholder?: string;
    pattern?: string;
    pattern_message?: string;
    min_length?: number;
    max_length?: number;
    transform?: 'uppercase' | 'lowercase' | 'none';
    format?: string;
    options?: { value: string; label: string }[];
    keyboard?: string;
};

export type CheckSummary = {
    slug: string;
    name: string;
    description: string | null;
    icon: string | null;
    category: { slug: string; name: string } | null;
    price: Money;
    version?: number;
};

export type CheckDetail = CheckSummary & {
    form: { fields: FormField[] };
    consent: { required: boolean; text: string; version: string } | null;
    purpose_required: boolean;
    action_label: string;
};

export type ResultField = { key?: string; label: string; value: string; copyable?: boolean; section?: string };
export type ResultSection = { label: string; columns: string[]; items: { label: string; value: string }[][] };

export type Run = {
    reference: string;
    check: { slug: string; name: string; icon: string | null; version?: number };
    status: 'pending' | 'processing' | 'completed' | 'failed';
    outcome: 'verified' | 'no_match' | 'failed' | null;
    outcome_label: string;
    price: Money;
    charged: Money;
    failure: { code: string; message: string } | null;
    inputs: { key: string; label: string; value: string }[];
    result: { fields: ResultField[]; rows: ResultSection[] } | null;
    result_expired: boolean;
    result_viewed?: boolean;
    result_available?: boolean;
    result_viewed_at?: string | null;
    provider_reference: string | null;
    created_at: string;
    completed_at: string | null;
    poll_after_ms: number | null;
};

export type WalletSummary = {
    currency: 'INR';
    posted: Money;
    reserved: Money;
    available: Money;
    pending_checks: number;
};

export type LedgerRow = {
    id: number;
    direction: 'credit' | 'debit';
    category: string;
    type_label: string;
    label: string;
    amount: Money;
    balance_after: Money;
    reference: string;
    reason: string | null;
    created_at: string;
    // admin-only
    posting_reference?: string;
    external_reference?: string | null;
    method?: string | null;
    admin?: string | null;
    reversible?: boolean;
    reverses_entry_id?: number | null;
    user?: { id: number; name: string };
};

export type Paginated<T> = {
    data: T[];
    links: { url: string | null; label: string; active: boolean }[];
    current_page: number;
    last_page: number;
    total: number;
};

export type SharedProps = {
    app: { name: string; razorpay_mode: string; environment: string; verification_environment?: string | null; notice?: string | null; support?: { email: string | null; phone: string | null } };
    admin: { id: number; name: string; email: string; role: string; permissions: string[]; badges?: { approvals: number; payments: number } } | null;
    user: { id: number; name: string; email: string; status: string; status_label: string } | null;
    flash: { success?: string | null; error?: string | null; generated_password?: string | null };
    errors: Record<string, string>;
};
