<?php

namespace App\Services\Notices;

class NoticeUrlGuard
{
    private const BLOCKED_SUFFIXES = ['.localhost', '.local', '.internal', '.localdomain', '.home.arpa'];

    private const TRACKING_PARAMS = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'fbclid', 'gclid', 'ref', 'mc_cid', 'mc_eid'];

    public function isAllowedPublicHttpsUrl(string $rawUrl): bool
    {
        if ($rawUrl === '' || strlen($rawUrl) > 2048) {
            return false;
        }
        $url = parse_url($rawUrl);
        if (! is_array($url) || strtolower($url['scheme'] ?? '') !== 'https') {
            return false;
        }
        if (isset($url['user']) || isset($url['pass']) || (isset($url['port']) && $url['port'] !== 443)) {
            return false;
        }
        $host = strtolower(rtrim(trim($url['host'] ?? '', '[]'), '.'));
        if ($host === '' || $host === 'localhost') {
            return false;
        }
        foreach (self::BLOCKED_SUFFIXES as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return false;
            }
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return $this->isPublicIp($host);
        }
        if (! str_contains($host, '.')) {
            return false;
        }
        foreach ($this->resolveHostIps($host) as $ip) {
            if (! $this->isPublicIp($ip)) {
                return false;
            }
        }

        return true;
    }

    public function isPublicIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    public function normalize(string $rawUrl): string
    {
        $parts = parse_url(trim($rawUrl));
        if (! is_array($parts) || empty($parts['host'])) {
            return trim($rawUrl);
        }
        $scheme = strtolower($parts['scheme'] ?? 'https');
        $host = strtolower($parts['host']);
        $path = isset($parts['path']) ? rtrim($parts['path'], '/') : '';
        $query = '';
        if (! empty($parts['query'])) {
            parse_str($parts['query'], $params);
            foreach (self::TRACKING_PARAMS as $tracking) {
                unset($params[$tracking]);
            }
            ksort($params);
            $query = $params ? '?'.http_build_query($params) : '';
        }

        return $scheme.'://'.$host.($path === '' ? '/' : $path).$query;
    }

    public function isLikelyOfficialHost(string $rawUrl): bool
    {
        $host = strtolower((string) parse_url($rawUrl, PHP_URL_HOST));

        return str_ends_with($host, '.gov.in')
            || str_ends_with($host, '.nic.in')
            || str_ends_with($host, '.ac.in')
            || str_ends_with($host, '.edu.in')
            || in_array($host, ['ibps.in', 'www.ibps.in', 'nta.ac.in', 'upsc.gov.in', 'ssc.gov.in'], true);
    }

    /**
     * @return list<string>
     */
    public function resolveHostIps(string $host): array
    {
        $ips = [];
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $record) {
                if (! empty($record['ip'])) {
                    $ips[] = $record['ip'];
                } elseif (! empty($record['ipv6'])) {
                    $ips[] = $record['ipv6'];
                }
            }
        }
        if ($ips === []) {
            $fallback = @gethostbynamel($host);
            if (is_array($fallback)) {
                $ips = $fallback;
            }
        }

        return $ips;
    }
}
