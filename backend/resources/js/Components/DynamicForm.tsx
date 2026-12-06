import { FormField } from '@/types';
import { Checkbox, Field, Input, Select } from './ui';

/** Client-side mirror of the server's form rules. The server is still the authority. */
export function validateField(f: FormField, raw: unknown): string | null {
    if (f.type === 'checkbox') return f.required && !raw ? 'This confirmation is required.' : null;
    let v = typeof raw === 'string' ? raw.trim() : '';
    if (f.type === 'number_text') v = v.replace(/\s+/g, '');
    if (f.transform === 'uppercase') v = v.toUpperCase();
    if (!v) return f.required ? `Enter ${f.label}.` : null;
    if (f.type === 'number_text' && !/^\d+$/.test(v)) return `${f.label} must contain digits only.`;
    if (f.min_length && v.length < f.min_length) return `${f.label} must be at least ${f.min_length} characters.`;
    if (f.max_length && v.length > f.max_length) return `${f.label} must be at most ${f.max_length} characters.`;
    if (f.pattern) {
        try {
            if (!new RegExp(f.pattern, 'u').test(v)) return f.pattern_message || `Enter a valid ${f.label}.`;
        } catch {
            /* invalid admin pattern: leave it to the server */
        }
    }
    if (f.type === 'dropdown' && f.options && !f.options.some((o) => o.value === v)) return `Choose ${f.label}.`;
    return null;
}

export function normalise(f: FormField, raw: unknown): unknown {
    if (f.type === 'checkbox') return !!raw;
    let v = typeof raw === 'string' ? raw : '';
    if (f.transform === 'uppercase') v = v.toUpperCase();
    if (f.transform === 'lowercase') v = v.toLowerCase();
    return v;
}

export default function DynamicForm({
    fields, values, errors, onChange, disabled, compact,
}: {
    fields: FormField[];
    values: Record<string, unknown>;
    errors: Record<string, string | undefined>;
    onChange: (key: string, value: unknown) => void;
    disabled?: boolean;
    compact?: boolean;
}) {
    return (
        <div className={compact ? 'space-y-3' : 'space-y-5'}>
            {fields.map((f) => {
                const id = `field-${f.key}`;
                const err = errors[f.key];
                if (f.type === 'checkbox') {
                    return (
                        <div key={f.key} className="space-y-1">
                            <Checkbox id={id} label={f.label} checked={!!values[f.key]} onChange={(v) => onChange(f.key, v)} />
                            {err && <p className="text-xs text-ee-rose" role="alert">{err}</p>}
                        </div>
                    );
                }
                return (
                    <Field key={f.key} label={f.label} htmlFor={id} error={err} hint={f.hint} required={f.required}>
                        {f.type === 'dropdown' ? (
                            <Select id={id} value={String(values[f.key] ?? '')} onChange={(e) => onChange(f.key, e.target.value)} invalid={!!err} disabled={disabled}>
                                <option value="">Select…</option>
                                {(f.options ?? []).map((o) => (
                                    <option key={o.value} value={o.value}>{o.label}</option>
                                ))}
                            </Select>
                        ) : (
                            <Input
                                id={id}
                                type={f.type === 'date' ? 'date' : 'text'}
                                inputMode={f.type === 'number_text' ? 'numeric' : undefined}
                                autoCapitalize={f.transform === 'uppercase' ? 'characters' : undefined}
                                autoComplete="off"
                                spellCheck={false}
                                placeholder={f.placeholder}
                                maxLength={f.max_length ? f.max_length + 4 : undefined}
                                value={String(values[f.key] ?? '')}
                                onChange={(e) => onChange(f.key, f.transform === 'uppercase' ? e.target.value.toUpperCase() : e.target.value)}
                                invalid={!!err}
                                disabled={disabled}
                                className={f.transform === 'uppercase' ? 'font-mono tracking-wider' : undefined}
                                aria-describedby={err ? `${id}-error` : undefined}
                            />
                        )}
                    </Field>
                );
            })}
        </div>
    );
}
