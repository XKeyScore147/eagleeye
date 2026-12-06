<?php

namespace App\Services\Verification\Transport;

/**
 * SSRF protection: only HTTPS to approved hostnames, and never to an address that resolves to
 * loopback, private, link-local, CGNAT, multicast or reserved ranges.
 */
class DestinationGuard
{
    /** @var callable(string): list<string> */
    private $resolver;

    public function __construct(?callable $resolver = null)
    {
        $this->resolver = $resolver ?? function (string $host): array {
            $ips = [];
            foreach ([DNS_A, DNS_AAAA] as $type) {
                foreach (@dns_get_record($host, $type) ?: [] as $r) {
                    $ips[] = $r['ip'] ?? $r['ipv6'] ?? null;
                }
            }
            if ($ips === []) {
                $ips = @gethostbynamel($host) ?: [];
            }

            return array_values(array_filter($ips));
        };
    }

    /** @return array{ok: bool, reason?: string, host?: string, ips?: list<string>} */
    public function check(string $url, array $allowedHosts): array
    {
        $parts = parse_url($url);
        if (! $parts || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])) {
            return ['ok' => false, 'reason' => 'Only https:// provider URLs are allowed.'];
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return ['ok' => false, 'reason' => 'Credentials in the URL are not allowed.'];
        }
        if (isset($parts['port']) && $parts['port'] !== 443) {
            return ['ok' => false, 'reason' => 'Only port 443 is allowed.'];
        }
        $host = strtolower(rtrim($parts['host'], '.'));
        $approved = array_map('strtolower', array_merge($allowedHosts, config('eagleeye.provider_http.approved_hosts', [])));
        if (! in_array($host, $approved, true)) {
            return ['ok' => false, 'reason' => "Host $host is not an approved provider host."];
        }
        if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP)) {
            return ['ok' => false, 'reason' => 'IP-address destinations are not allowed; use the provider hostname.'];
        }
        $ips = ($this->resolver)($host);
        if ($ips === []) {
            return ['ok' => false, 'reason' => "Host $host did not resolve."];
        }
        foreach ($ips as $ip) {
            if (! self::isPublicIp($ip)) {
                return ['ok' => false, 'reason' => "Host $host resolves to a non-public address."];
            }
        }

        return ['ok' => true, 'host' => $host, 'ips' => $ips];
    }

    public static function isPublicIp(string $ip): bool
    {
        if (! filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }
        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }
        // Ranges PHP's flags miss.
        $blocked = ['100.64.0.0/10', '192.0.0.0/24', '192.0.2.0/24', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4', 'fc00::/7', 'fe80::/10', 'ff00::/8', '::ffff:0:0/96', '64:ff9b::/96'];
        foreach ($blocked as $cidr) {
            if (self::inCidr($ip, $cidr)) {
                return false;
            }
        }

        return true;
    }

    private static function inCidr(string $ip, string $cidr): bool
    {
        [$net, $bits] = explode('/', $cidr);
        $ipBin = @inet_pton($ip);
        $netBin = @inet_pton($net);
        if ($ipBin === false || $netBin === false || strlen($ipBin) !== strlen($netBin)) {
            return false;
        }
        $bits = (int) $bits;
        $bytes = intdiv($bits, 8);
        if (substr($ipBin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
            return false;
        }
        $rem = $bits % 8;
        if ($rem === 0) {
            return true;
        }
        $mask = chr((0xFF << (8 - $rem)) & 0xFF);

        return (ord($ipBin[$bytes]) & ord($mask)) === (ord($netBin[$bytes]) & ord($mask));
    }
}
