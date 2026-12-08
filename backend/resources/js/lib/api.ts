import axios, { AxiosError } from 'axios';

/** The portal's client: the customer API on the browser session (+ XSRF), served at /portal-api/v1. */
export const api = axios.create({
    baseURL: '/portal-api/v1',
    withCredentials: true,
    withXSRFToken: true,
    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
});

export type ApiErrorBody = { error: { code: string; message: string; details?: Record<string, any> } };

export function apiError(e: unknown): { code: string; message: string; fields: Record<string, string>; details: Record<string, any> } {
    const err = e as AxiosError<ApiErrorBody>;
    const body = err.response?.data?.error;
    if (!body) {
        if (err.response) return { code: `http_${err.response.status}`, message: 'Something went wrong on our side. Please try again in a moment.', fields: {}, details: {} };
        return { code: 'network_error', message: 'Could not reach EagleEye. Check your connection and try again.', fields: {}, details: {} };
    }
    const fields: Record<string, string> = {};
    Object.entries((body.details?.fields ?? {}) as Record<string, string[] | string>).forEach(([k, v]) => {
        fields[k] = Array.isArray(v) ? v[0] : v;
    });
    return { code: body.code, message: body.message, fields, details: body.details ?? {} };
}

export function newIdempotencyKey(prefix = 'web'): string {
    const rnd = crypto.getRandomValues(new Uint8Array(12));
    return `${prefix}-${Array.from(rnd, (b) => b.toString(16).padStart(2, '0')).join('')}`;
}

/** Admin panel JSON endpoints (session + CSRF). */
export const adminApi = axios.create({
    withCredentials: true,
    withXSRFToken: true,
    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
});

/** RFC 4122 v4 UUID. crypto.randomUUID only exists on HTTPS/localhost, so build it from getRandomValues (works on plain HTTP too). */
export function uuid(): string {
    const b = crypto.getRandomValues(new Uint8Array(16));
    b[6] = (b[6] & 0x0f) | 0x40;
    b[8] = (b[8] & 0x3f) | 0x80;
    const h = Array.from(b, (x) => x.toString(16).padStart(2, '0')).join('');
    return `${h.slice(0, 8)}-${h.slice(8, 12)}-${h.slice(12, 16)}-${h.slice(16, 20)}-${h.slice(20)}`;
}
