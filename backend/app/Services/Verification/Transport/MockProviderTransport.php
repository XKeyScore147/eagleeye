<?php

namespace App\Services\Verification\Transport;

/**
 * Local provider simulator so the full wallet + verification flow can be demonstrated before
 * live credentials exist. The scenario is chosen from the submitted input values:
 *
 *   contains NOMAT   or equals 00000000  -> HTTP 200, valid completed lookup, no match
 *   contains ERROR   or equals 99999200  -> HTTP 200 carrying a provider error
 *   contains BADJS   or equals 99999999  -> HTTP 200 with malformed (non-JSON) content
 *   contains FAILS   or equals 99999500  -> HTTP 500
 *   contains TIMEO   or equals 99999408  -> timeout
 *   anything else                        -> HTTP 200, valid completed verification (match)
 */
class MockProviderTransport implements ProviderTransport
{
    public const SCENARIOS = [
        'no_match' => ['NOMAT', '00000000'],
        'provider_error' => ['ERROR', '99999200'],
        'malformed' => ['BADJS', '99999999'],
        'http_500' => ['FAILS', '99999500'],
        'timeout' => ['TIMEO', '99999408'],
    ];

    public function send(array $request, array $allowedHosts): ProviderResponse
    {
        $values = [];
        array_walk_recursive($request, function ($v, $k) use (&$values) {
            if (is_scalar($v)) {
                $values[] = strtoupper((string) $v);
            }
        });
        $haystack = implode('|', array_merge($values, [strtoupper(json_encode($request['query'] ?? []))]));
        $scenario = 'match';
        foreach (self::SCENARIOS as $name => [$token, $digits]) {
            if (str_contains($haystack, $token) || in_array($digits, $values, true)) {
                $scenario = $name;
                break;
            }
        }

        $fixture = $request['mock_fixture'] ?? 'generic';
        $requestId = 'mock_'.substr(hash('sha256', $haystack.microtime()), 0, 12);
        $ms = random_int(180, 900);

        return match ($scenario) {
            'timeout' => ProviderResponse::failure('timeout', $request['timeout_seconds'] * 1000, 'Provider did not respond in time.'),
            'http_500' => new ProviderResponse(500, json_encode(['message' => 'Internal server error', 'request_id' => $requestId]), ['Content-Type' => ['application/json']], null, $ms),
            'malformed' => new ProviderResponse(200, '<html><body>Bad gateway</body></html>', ['Content-Type' => ['text/html']], null, $ms),
            'provider_error' => new ProviderResponse(200, json_encode(['status' => 'error', 'code' => 'SOURCE_UNAVAILABLE', 'message' => 'Government source is not responding. Try again later.', 'request_id' => $requestId]), ['Content-Type' => ['application/json']], null, $ms),
            'no_match' => new ProviderResponse(200, json_encode(['status' => 'success', 'request_id' => $requestId, 'data' => ['result' => 'NOT_FOUND']]), ['Content-Type' => ['application/json']], null, $ms),
            default => new ProviderResponse(200, json_encode(['status' => 'success', 'request_id' => $requestId, 'data' => array_merge(['result' => 'FOUND'], self::matchData($fixture, $request))]), ['Content-Type' => ['application/json']], null, $ms),
        };
    }

    public static function matchData(string $fixture, array $request): array
    {
        $in = array_merge($request['query'] ?? [], is_array($request['body'] ?? null) ? $request['body'] : []);
        $first = fn (array $keys) => collect($keys)->map(fn ($k) => data_get($in, $k))->filter()->first();

        return match ($fixture) {
            'pan' => [
                'pan' => $first(['pan', 'id_number', 'pan_number']) ?? 'ABCDE1234F',
                'name_on_card' => 'RAHUL KUMAR SHARMA',
                'category' => 'Individual',
                'pan_status' => 'VALID',
                'aadhaar_seeding_status' => 'Y',
                'last_updated' => '2025-08-14',
            ],
            'din' => [
                'din' => $first(['din', 'din_number', 'id_number']) ?? '01234567',
                'director_name' => 'PRIYA MENON',
                'din_status' => 'Approved',
                'date_of_appointment' => '2019-04-01',
                'companies' => [
                    ['cin' => 'U72900KA2019PTC123456', 'company_name' => 'NORTHWIND ANALYTICS PRIVATE LIMITED', 'designation' => 'Director', 'appointed_on' => '2019-04-01'],
                    ['cin' => 'U74999MH2021PTC654321', 'company_name' => 'BLUEHARBOR LOGISTICS PRIVATE LIMITED', 'designation' => 'Additional Director', 'appointed_on' => '2021-11-15'],
                ],
            ],
            'rc' => [
                'rc_number' => $first(['rc_number', 'vehicle_number', 'id_number']) ?? 'MH12AB1234',
                'registration_status' => 'ACTIVE',
                'vehicle_class' => 'Motor Car (LMV)',
                'maker_model' => 'MARUTI SUZUKI / SWIFT VXI',
                'fuel_type' => 'PETROL',
                'registration_date' => '2021-02-18',
                'owner_name' => 'ANIL VERMA',
                'insurance_upto' => '2027-02-17',
                'fitness_upto' => '2036-02-17',
                'rto' => 'PUNE, MAHARASHTRA',
            ],
            default => ['echo' => $in],
        };
    }
}
