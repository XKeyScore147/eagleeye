<?php

namespace App\Services\Verification;

use App\Support\JsonPath;
use App\Support\Money;
use Carbon\Carbon;

/**
 * Maps a provider payload into the result layout configured in the response builder.
 * Schema: {reference_path, fields:[{path,label,section,format,mask,show_when,outcomes}],
 *          repeatables:[{path,label,max_rows,columns:[{path,label,format,mask}]}]}
 */
class ResultMapper
{
    public const FORMATS = ['text', 'uppercase', 'title', 'date', 'datetime', 'boolean', 'number', 'currency_rupees', 'currency_paise', 'list'];
    public const MASKS = ['none', 'last4', 'first2last2', 'full', 'email'];

    public function __construct(private readonly OutcomeEvaluator $evaluator = new OutcomeEvaluator) {}

    /** @return array{fields: list<array>, rows: list<array>, provider_reference: ?string} */
    public function map(?array $json, array $schema, string $outcome): array
    {
        if (! is_array($json)) {
            return ['fields' => [], 'rows' => [], 'provider_reference' => null];
        }

        $fields = [];
        foreach ($schema['fields'] ?? [] as $f) {
            if (! empty($f['outcomes']) && ! in_array($outcome, $f['outcomes'], true)) {
                continue;
            }
            if (! empty($f['show_when']) && ! $this->evaluator->matches($json, ['conditions' => [$f['show_when']]])) {
                continue;
            }
            $raw = JsonPath::get($json, $f['path'] ?? '');
            if (is_array($raw) && array_is_list($raw) && $raw !== [] && count(array_filter($raw, fn ($x) => ! is_scalar($x))) === 0) {
                // A list of plain values (e.g. ["Savings", "Credit card"]) is shown joined.
                $raw = implode(', ', array_map(fn ($x) => is_bool($x) ? ($x ? 'true' : 'false') : (string) $x, $raw));
            }
            if ($raw === JsonPath::MISSING || $raw === null || $raw === '' || is_array($raw)) {
                if (empty($f['show_if_empty'])) {
                    continue;
                }
                $raw = null;
            }
            $fields[] = [
                'key' => $f['key'] ?? md5($f['path']),
                'label' => $f['label'] ?? $f['path'],
                'value' => $raw === null ? '—' : $this->present($raw, $f),
                'copyable' => (bool) ($f['copyable'] ?? false),
            ] + (! empty($f['section']) ? ['section' => mb_substr((string) $f['section'], 0, 60)] : []);
        }

        $rows = [];
        foreach ($schema['repeatables'] ?? [] as $rep) {
            if (! empty($rep['outcomes']) && ! in_array($outcome, $rep['outcomes'], true)) {
                continue;
            }
            $items = JsonPath::get($json, $rep['path'] ?? '');
            if (! is_array($items) || ! array_is_list($items)) {
                continue;
            }
            $section = ['label' => $rep['label'] ?? 'Details', 'columns' => array_column($rep['columns'] ?? [], 'label'), 'items' => []];
            foreach (array_slice($items, 0, (int) ($rep['max_rows'] ?? 50)) as $item) {
                $row = [];
                foreach ($rep['columns'] ?? [] as $col) {
                    $v = JsonPath::get($item, $col['path'] ?? '');
                    $row[] = ['label' => $col['label'] ?? $col['path'], 'value' => $v === JsonPath::MISSING || $v === null || is_array($v) ? '—' : $this->present($v, $col)];
                }
                $section['items'][] = $row;
            }
            $rows[] = $section;
        }

        $ref = ! empty($schema['reference_path']) ? JsonPath::get($json, $schema['reference_path']) : JsonPath::MISSING;

        return [
            'fields' => $fields,
            'rows' => $rows,
            'provider_reference' => is_scalar($ref) && $ref !== JsonPath::MISSING ? mb_substr((string) $ref, 0, 120) : null,
        ];
    }

    private function present(mixed $raw, array $f): string
    {
        // Values are shown in full: masking was removed. An old "mask" setting on a field is ignored.
        return $this->format($raw, $f['format'] ?? 'text');
    }

    private function format(mixed $raw, string $format): string
    {
        $s = is_bool($raw) ? ($raw ? 'true' : 'false') : (string) $raw;
        try {
            return match ($format) {
                'uppercase' => mb_strtoupper($s),
                'title' => mb_convert_case(mb_strtolower($s), MB_CASE_TITLE),
                'date' => Carbon::parse($s)->format('d M Y'),
                'datetime' => Carbon::parse($s)->format('d M Y, h:i A'),
                'boolean' => in_array(mb_strtolower($s), ['true', '1', 'y', 'yes', 'active', 'valid'], true) ? 'Yes' : 'No',
                'number' => is_numeric($s) ? number_format((float) $s, str_contains($s, '.') ? 2 : 0) : $s,
                'currency_rupees' => is_numeric($s) ? Money::format((int) round((float) $s * 100)) : $s,
                'currency_paise' => is_numeric($s) ? Money::format((int) $s) : $s,
                default => $s,
            };
        } catch (\Throwable) {
            return $s;
        }
    }
}
