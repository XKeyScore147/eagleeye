<?php

namespace App\Services\Verification;

use App\Support\ApiError;
use Illuminate\Support\Facades\Validator;

/**
 * Admin-configured input form. Field shape:
 * {key, label, type: text|number_text|date|dropdown|checkbox, required, hint, placeholder,
 *  pattern, min_length, max_length, transform: uppercase|lowercase|none, options:[{value,label}],
 *  maps_to: "body.path" | "query.name" | "header.Name", mask: none|last4|first2last2|full, sample}
 */
class FormSchema
{
    public const TYPES = ['text', 'number_text', 'date', 'dropdown', 'checkbox'];

    public function __construct(private readonly array $schema) {}

    public function fields(): array
    {
        return $this->schema['fields'] ?? [];
    }

    /** Validate and normalise inputs; throws ApiError(422) with per-field messages. */
    public function validate(array $input): array
    {
        $rules = [];
        $messages = [];
        $attributes = [];
        $clean = [];

        foreach ($this->fields() as $f) {
            $key = $f['key'];
            $value = $input[$key] ?? null;
            if (is_string($value)) {
                $value = trim($value);
                $value = match ($f['transform'] ?? 'none') {
                    'uppercase' => mb_strtoupper($value),
                    'lowercase' => mb_strtolower($value),
                    default => $value,
                };
                if (($f['type'] ?? 'text') === 'number_text' || ($f['strip_spaces'] ?? false)) {
                    $value = preg_replace('/\s+/', '', $value);
                }
            }
            $clean[$key] = $value;
            $attributes[$key] = $f['label'] ?? $key;

            $r = [! empty($f['required']) ? 'required' : 'nullable'];
            switch ($f['type'] ?? 'text') {
                case 'number_text':
                    $r[] = 'string';
                    $r[] = 'regex:/^\d+$/';
                    $messages["$key.regex"] = ($f['label'] ?? $key).' must contain digits only.';
                    break;
                case 'date':
                    $r[] = 'date_format:'.($f['format'] ?? 'Y-m-d');
                    break;
                case 'dropdown':
                    $r[] = 'in:'.implode(',', array_map(fn ($o) => str_replace(',', '', (string) $o['value']), $f['options'] ?? []));
                    break;
                case 'checkbox':
                    $r = [! empty($f['required']) ? 'accepted' : 'boolean'];
                    break;
                default:
                    $r[] = 'string';
            }
            if (! empty($f['min_length'])) {
                $r[] = 'min:'.(int) $f['min_length'];
            }
            if (! empty($f['max_length'])) {
                $r[] = 'max:'.(int) $f['max_length'];
            } elseif (in_array($f['type'] ?? 'text', ['text', 'number_text'], true)) {
                $r[] = 'max:255';
            }
            if (! empty($f['pattern'])) {
                $r[] = 'regex:/'.str_replace('/', '\/', $f['pattern']).'/u';
                $messages["$key.regex"] = $f['pattern_message'] ?? ('Enter a valid '.($f['label'] ?? $key).'.');
            }
            $rules[$key] = $r;
        }

        $v = Validator::make($clean, $rules, $messages, $attributes);
        if ($v->fails()) {
            throw new ApiError('validation_failed', 'Check the highlighted fields.', 422, ['fields' => $v->errors()->toArray()]);
        }

        // Unknown keys are dropped; checkbox values are normalised to booleans.
        foreach ($this->fields() as $f) {
            if (($f['type'] ?? '') === 'checkbox') {
                $clean[$f['key']] = filter_var($clean[$f['key']], FILTER_VALIDATE_BOOLEAN);
            }
        }

        return array_intersect_key($clean, array_flip(array_column($this->fields(), 'key')));
    }

    /** Inputs as shown in history and admin views. */
    /** Inputs as label/value pairs for history, in full (masking was removed). */
    public function mask(array $inputs): array
    {
        $out = [];
        foreach ($this->fields() as $f) {
            if (! array_key_exists($f['key'], $inputs)) {
                continue;
            }
            $v = $inputs[$f['key']];
            $out[] = [
                'key' => $f['key'],
                'label' => $f['label'] ?? $f['key'],
                'value' => is_bool($v) ? ($v ? 'Yes' : 'No') : (string) $v,
            ];
        }

        return $out;
    }

    /** Public schema sent to the app and portal (no request mapping details). */
    public function publicFields(): array
    {
        return array_map(fn ($f) => array_filter([
            'key' => $f['key'],
            'label' => $f['label'] ?? $f['key'],
            'type' => $f['type'] ?? 'text',
            'required' => (bool) ($f['required'] ?? false),
            'hint' => $f['hint'] ?? null,
            'placeholder' => $f['placeholder'] ?? null,
            'pattern' => $f['pattern'] ?? null,
            'pattern_message' => $f['pattern_message'] ?? null,
            'min_length' => $f['min_length'] ?? null,
            'max_length' => $f['max_length'] ?? null,
            'transform' => $f['transform'] ?? null,
            'format' => ($f['type'] ?? '') === 'date' ? ($f['format'] ?? 'Y-m-d') : null,
            'options' => ($f['type'] ?? '') === 'dropdown' ? ($f['options'] ?? []) : null,
            'keyboard' => ($f['type'] ?? '') === 'number_text' ? 'number' : null,
        ], fn ($v) => $v !== null), $this->fields());
    }

    public function validateDefinition(): array
    {
        $errors = [];
        $keys = [];
        foreach ($this->fields() as $i => $f) {
            $k = $f['key'] ?? '';
            if (! preg_match('/^[a-z][a-z0-9_]{0,40}$/', $k)) {
                $errors[] = "Field #".($i + 1).': key must be lowercase letters, digits or underscores.';
            }
            if (in_array($k, $keys, true)) {
                $errors[] = "Field key \"$k\" is used twice.";
            }
            $keys[] = $k;
            if (! in_array($f['type'] ?? 'text', self::TYPES, true)) {
                $errors[] = "Field \"$k\" has an unsupported type.";
            }
            if (($f['type'] ?? '') === 'dropdown' && empty($f['options'])) {
                $errors[] = "Dropdown \"$k\" needs at least one option.";
            }
            if (! empty($f['pattern']) && @preg_match('/'.str_replace('/', '\/', $f['pattern']).'/u', '') === false) {
                $errors[] = "Field \"$k\" has an invalid validation pattern.";
            }
        }

        return $errors;
    }
}
