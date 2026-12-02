<?php

namespace LabelDesk\Addons\EnterpriseConnect\Security;

use RuntimeException;

/**
 * Server-Side Request Forgery guard for every outbound URL this add-on will call
 * on an operator's instruction: parent endpoints and webhook endpoints.
 *
 * A URL is accepted only when it is HTTPS, its host is a public name/address, and
 * EVERY address the host resolves to is public. Resolution happens here and must
 * be repeated at request time (assertUrl before each call) so a name that later
 * points at a private address — DNS rebinding — is rejected on use, not only at
 * configuration time.
 *
 * Rejected: non-HTTPS, loopback, RFC1918 private, link-local, unique-local,
 * carrier-grade NAT, the cloud metadata address, and blocked host names/suffixes.
 */
class SsrfGuard
{
    /** @throws RuntimeException */
    public function assertUrl(string $url): void
    {
        $config = (array) config('enterprise-connect.ssrf', []);

        $url = trim($url);
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if (($config['require_https'] ?? true) && $scheme !== 'https') {
            throw new RuntimeException('The endpoint must use https://.');
        }

        $host = parse_url($url, PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            throw new RuntimeException('The endpoint URL is invalid.');
        }
        $host = rtrim(strtolower($host), '.');
        $bracketless = trim($host, '[]');

        foreach ((array) ($config['blocked_literals'] ?? []) as $literal) {
            if ($host === strtolower($literal) || $bracketless === strtolower(trim($literal, '[]'))) {
                throw new RuntimeException('The endpoint address is not allowed.');
            }
        }
        foreach ((array) ($config['blocked_hosts'] ?? []) as $blocked) {
            if ($host === strtolower($blocked)) {
                throw new RuntimeException('The endpoint host is not allowed.');
            }
        }
        foreach ((array) ($config['blocked_host_suffixes'] ?? []) as $suffix) {
            if (str_ends_with($host, strtolower($suffix))) {
                throw new RuntimeException('The endpoint host is not allowed.');
            }
        }

        foreach ($this->resolve($bracketless) as $ip) {
            $this->assertPublicIp($ip, $config);
        }
    }

    public function passes(string $url): bool
    {
        try {
            $this->assertUrl($url);

            return true;
        } catch (RuntimeException) {
            return false;
        }
    }

    /**
     * Every IP the host resolves to. A literal IP resolves to itself. An
     * unresolvable name is treated as a single "unknown" that fails the public
     * check (fail-closed), so a name we cannot verify is never called.
     *
     * @return list<string>
     */
    protected function resolve(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }

        $ips = [];
        $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];
        foreach ($records as $record) {
            if (! empty($record['ip'])) {
                $ips[] = $record['ip'];
            }
            if (! empty($record['ipv6'])) {
                $ips[] = $record['ipv6'];
            }
        }

        if ($ips === []) {
            // gethostbyname only does IPv4; it returns the host unchanged on failure.
            $v4 = gethostbyname($host);
            if ($v4 !== $host && filter_var($v4, FILTER_VALIDATE_IP)) {
                $ips[] = $v4;
            }
        }

        return $ips === [] ? ['0.0.0.0'] : array_values(array_unique($ips));
    }

    /**
     * @param  array<string, mixed>  $config
     *
     * @throws RuntimeException
     */
    protected function assertPublicIp(string $ip, array $config): void
    {
        // Reject anything that is not a global unicast address outright.
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            throw new RuntimeException('The endpoint resolves to a non-public address.');
        }

        foreach ((array) ($config['blocked_cidrs'] ?? []) as $cidr) {
            if ($this->ipInCidr($ip, $cidr)) {
                throw new RuntimeException('The endpoint resolves to a blocked address range.');
            }
        }
    }

    protected function ipInCidr(string $ip, string $cidr): bool
    {
        if (! str_contains($cidr, '/')) {
            return $ip === $cidr;
        }

        [$subnet, $bits] = explode('/', $cidr, 2);
        $bits = (int) $bits;

        $ipBin = @inet_pton($ip);
        $subnetBin = @inet_pton($subnet);
        if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
            return false; // different families, not a match
        }

        $bytes = intdiv($bits, 8);
        $remainder = $bits % 8;

        if ($bytes > 0 && strncmp($ipBin, $subnetBin, $bytes) !== 0) {
            return false;
        }
        if ($remainder === 0) {
            return true;
        }

        $mask = chr(0xFF << (8 - $remainder) & 0xFF);

        return (ord($ipBin[$bytes]) & ord($mask)) === (ord($subnetBin[$bytes]) & ord($mask));
    }
}
