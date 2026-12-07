<?php

namespace App\Services\Builder;

/**
 * Decides what each literal value in an imported cURL sample should become:
 *  - "reference": a per-request id the provider wants unique, sent as {{meta.reference}};
 *  - "constant":  a fixed setting (consent flags, modes, versions, booleans) left as it is;
 *  - "field":     something the customer types, with a type, validation and label inferred
 *                 from the key name and, failing that, the sample value's shape.
 *
 * Sample values are never copied into the form: they are often real people's details.
 */
class FieldInference
{
    private const REFERENCE_KEYS = '/^(reference|ref|ref_?id|reference_?id|request_?id|req_?id|client_?ref(erence)?(_?id)?|txn_?id|transaction_?id|order_?id|trace_?id|unique_?id|external_?id|idempotency_?key|merchant_?ref(erence)?)$/i';

    private const CONSTANT_KEYS = '/^(consent|consent_?flag|purpose|mode|version|api_?version|type|channel|lang(uage)?|format|source|env(ironment)?|product|service|category|is_?[a-z_]+|include_?[a-z_]+|with_?[a-z_]+|callback_?url|webhook_?url|redirect_?url)$/i';

    /**
     * @return array{kind: 'reference'|'constant'|'field', field?: array}
     */
    public function infer(string $key, mixed $sample): array
    {
        $k = strtolower($key);
        $v = is_scalar($sample) ? trim((string) $sample) : '';

        if (preg_match(self::REFERENCE_KEYS, $k)) {
            return ['kind' => 'reference'];
        }
        if (is_bool($sample) || preg_match(self::CONSTANT_KEYS, $k) || (is_string($sample) && preg_match('/^(y|n|yes|no|true|false|on|off)$/i', $v))) {
            return ['kind' => 'constant'];
        }

        $field = $this->byKey($k, $v) ?? $this->byValue($k, $v);
        if ($field === null) {
            if (is_int($sample) || is_float($sample)) {
                // Bare numbers with no recognisable meaning (limits, page sizes, flags) are settings.
                return ['kind' => 'constant'];
            }
            $field = ['type' => 'text', 'label' => $this->humanize($key), 'max_length' => 255, 'mask' => 'first2last2'];
        }

        return ['kind' => 'field', 'field' => $field + ['required' => true]];
    }

    private function byKey(string $k, string $v): ?array
    {
        return match (true) {
            (bool) preg_match('/(^|_)(mobile|phone|msisdn|contact)(_?(no|number|num))?$|^mobile|^phone/', $k) => [
                'type' => 'number_text', 'label' => 'Mobile number', 'placeholder' => '9876543210',
                'min_length' => 10, 'max_length' => 10, 'pattern' => '^[6-9][0-9]{9}$',
                'pattern_message' => 'Enter a 10-digit Indian mobile number.', 'mask' => 'last4',
            ],
            (bool) preg_match('/(^|_)pan(_?(no|number|num|id))?$/', $k) => $this->pan(),
            (bool) preg_match('/(^|_)(aadhaa?r|uid)(_?(no|number|num))?$/', $k) => [
                'type' => 'number_text', 'label' => 'Aadhaar number', 'placeholder' => '123412341234',
                'min_length' => 12, 'max_length' => 12, 'pattern' => '^[2-9][0-9]{11}$',
                'pattern_message' => 'Enter a 12-digit Aadhaar number.', 'mask' => 'last4',
            ],
            (bool) preg_match('/(^|_)din(_?(no|number|num))?$/', $k) => [
                'type' => 'number_text', 'label' => 'DIN', 'placeholder' => '01234567',
                'min_length' => 8, 'max_length' => 8, 'pattern_message' => 'Enter an 8-digit DIN.', 'mask' => 'last4',
            ],
            (bool) preg_match('/(^|_)gst(in)?(_?(no|number|num))?$/', $k) => [
                'type' => 'text', 'label' => 'GSTIN', 'placeholder' => '27ABCDE1234F1Z5', 'transform' => 'uppercase',
                'min_length' => 15, 'max_length' => 15, 'pattern' => '^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][0-9A-Z]Z[0-9A-Z]$',
                'pattern_message' => 'Enter a valid 15-character GSTIN.', 'mask' => 'first2last2',
            ],
            (bool) preg_match('/(^|_)(rc|vehicle|registration|reg)(_?(no|number|num))?$/', $k) => [
                'type' => 'text', 'label' => 'Vehicle registration number', 'placeholder' => 'MH12AB1234', 'transform' => 'uppercase',
                'strip_spaces' => true, 'min_length' => 6, 'max_length' => 12, 'pattern' => '^[A-Z0-9]+$',
                'pattern_message' => 'Use letters and digits only, without spaces.', 'mask' => 'first2last2',
            ],
            (bool) preg_match('/(^|_)ifsc(_?code)?$/', $k) => [
                'type' => 'text', 'label' => 'IFSC', 'placeholder' => 'HDFC0001234', 'transform' => 'uppercase',
                'min_length' => 11, 'max_length' => 11, 'pattern' => '^[A-Z]{4}0[A-Z0-9]{6}$',
                'pattern_message' => 'Enter a valid 11-character IFSC.', 'mask' => 'none',
            ],
            (bool) preg_match('/(^|_)(account|acc|acct|bank_?account)(_?(no|number|num))?$/', $k) => [
                'type' => 'number_text', 'label' => 'Bank account number', 'placeholder' => '123456789012',
                'min_length' => 9, 'max_length' => 18, 'mask' => 'last4',
            ],
            (bool) preg_match('/(^|_)e?mail(_?id|_?address)?$/', $k) => $this->email(),
            (bool) preg_match('/(^|_)(dob|date_?of_?birth|birth_?date|birthday)$/', $k) => $this->date('Date of birth', $v),
            (bool) preg_match('/(^|_)date$/', $k) => $this->date($this->humanize($k), $v),
            (bool) preg_match('/(^|_)(pin_?code|pin|postal_?code|zip(_?code)?)$/', $k) => [
                'type' => 'number_text', 'label' => 'PIN code', 'placeholder' => '400001',
                'min_length' => 6, 'max_length' => 6, 'mask' => 'none',
            ],
            (bool) preg_match('/(^|_)(passport)(_?(no|number|num))?$/', $k) => [
                'type' => 'text', 'label' => 'Passport number', 'placeholder' => 'A1234567', 'transform' => 'uppercase',
                'min_length' => 8, 'max_length' => 8, 'pattern' => '^[A-Z][0-9]{7}$', 'mask' => 'first2last2',
            ],
            (bool) preg_match('/(^|_)(voter_?id|epic)(_?(no|number|num))?$/', $k) => [
                'type' => 'text', 'label' => 'Voter ID (EPIC) number', 'placeholder' => 'ABC1234567', 'transform' => 'uppercase',
                'min_length' => 10, 'max_length' => 10, 'pattern' => '^[A-Z]{3}[0-9]{7}$', 'mask' => 'first2last2',
            ],
            (bool) preg_match('/(^|_)(dl|driving_?licen[cs]e)(_?(no|number|num))?$/', $k) => [
                'type' => 'text', 'label' => 'Driving licence number', 'placeholder' => 'MH1220110012345', 'transform' => 'uppercase',
                'strip_spaces' => true, 'min_length' => 10, 'max_length' => 20, 'mask' => 'first2last2',
            ],
            (bool) preg_match('/(^|_)(cin|llpin)(_?(no|number|num))?$/', $k) => [
                'type' => 'text', 'label' => strtoupper(preg_replace('/_.*/', '', $k)), 'transform' => 'uppercase',
                'min_length' => 7, 'max_length' => 21, 'mask' => 'none',
            ],
            (bool) preg_match('/(^|_)((full_?|first_?|last_?|middle_?|father_?s?_?|holder_?)?name)$/', $k) => [
                'type' => 'text', 'label' => $k === 'name' ? 'Full name' : $this->humanize($k), 'placeholder' => $k === 'name' ? 'Full name as on the ID' : null,
                'min_length' => 2, 'max_length' => 100, 'mask' => 'none',
            ],
            default => null,
        };
    }

    /** When the key says nothing useful (e.g. "id_number", "value"), recognise common ID shapes. */
    private function byValue(string $k, string $v): ?array
    {
        return match (true) {
            (bool) preg_match('/^[A-Z]{5}[0-9]{4}[A-Z]$/i', $v) => $this->pan(),
            (bool) preg_match('/^(\+?91)?[6-9][0-9]{9}$/', $v) => $this->byKey('mobile', $v),
            (bool) preg_match('/^[^@\s]+@[^@\s]+\.[a-z]{2,}$/i', $v) => $this->email(),
            (bool) preg_match('/^\d{4}-\d{2}-\d{2}$|^\d{2}[-\/]\d{2}[-\/]\d{4}$/', $v) => $this->date($this->humanize($k), $v),
            (bool) preg_match('/^[0-9]+$/', $v) && strlen($v) >= 4 => [
                'type' => 'number_text', 'label' => $this->humanize($k), 'max_length' => max(4, strlen($v) * 2), 'mask' => 'last4',
            ],
            default => null,
        };
    }

    private function pan(): array
    {
        return [
            'type' => 'text', 'label' => 'PAN', 'placeholder' => 'ABCDE1234F', 'transform' => 'uppercase',
            'min_length' => 10, 'max_length' => 10, 'pattern' => '^[A-Z]{5}[0-9]{4}[A-Z]$',
            'pattern_message' => 'Enter a valid 10-character PAN, like ABCDE1234F.', 'mask' => 'first2last2',
        ];
    }

    private function email(): array
    {
        return ['type' => 'text', 'label' => 'Email address', 'placeholder' => 'name@example.com', 'transform' => 'lowercase', 'max_length' => 254, 'pattern' => '^[^@\s]+@[^@\s]+\.[A-Za-z]{2,}$', 'pattern_message' => 'Enter a valid email address.', 'mask' => 'first2last2'];
    }

    private function date(string $label, string $sample): array
    {
        $format = match (true) {
            (bool) preg_match('/^\d{2}-\d{2}-\d{4}$/', $sample) => 'd-m-Y',
            (bool) preg_match('/^\d{2}\/\d{2}\/\d{4}$/', $sample) => 'd/m/Y',
            default => 'Y-m-d',
        };

        return ['type' => 'date', 'label' => $label, 'format' => $format, 'mask' => 'none'];
    }

    public function humanize(string $key): string
    {
        $words = trim(preg_replace('/[_\-.]+|(?<=[a-z])(?=[A-Z])/', ' ', $key));

        return ucfirst(strtolower($words)) ?: 'Value';
    }
}
