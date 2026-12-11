<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Throwable;

class WhoisService
{
    public function lookup(string $domain): array
    {
        $domain = $this->normalizeDomain($domain);

        $rdap = $this->lookupRdap($domain);

        if ($rdap['expires_at'] ?? null) {
            return $rdap;
        }

        $whois = $this->lookupWhois($domain);

        if ($whois['expires_at'] ?? null) {
            return $whois;
        }

        if (($rdap['raw_whois'] ?? '') !== '') {
            $rdap['success'] = false;
            $rdap['error'] = $rdap['error'] ?? 'Дата истечения не найдена в RDAP';

            return $rdap;
        }

        $whois['success'] = false;

        return $whois;
    }

    protected function lookupWhois(string $domain): array
    {
        $socket = $this->lookupWhoisSocket($domain);

        if ($socket['expires_at'] ?? null) {
            return $socket;
        }

        $command = $this->lookupWhoisCommand($domain);

        if ($command['expires_at'] ?? null) {
            return $command;
        }

        if (($socket['raw_whois'] ?? '') !== '') {
            return $socket;
        }

        return $command;
    }

    protected function lookupWhoisSocket(string $domain): array
    {
        $ascii = $this->toAscii($domain);
        $server = $this->whoisServer($ascii);

        if (! $server) {
            return $this->failure($domain, 'WHOIS-сервер для зоны не найден');
        }

        $output = $this->queryWhois($server, $ascii);

        if ($output === null) {
            return $this->failure($domain, 'WHOIS-сервер не ответил');
        }

        $expiresAt = $this->extractExpiryDate($output);

        if (! $expiresAt) {
            $referral = $this->extractReferralServer($output);

            if ($referral && strcasecmp($referral, $server) !== 0) {
                $referred = $this->queryWhois($referral, $ascii);

                if ($referred) {
                    $output .= "\n".$referred;
                    $expiresAt = $this->extractExpiryDate($referred);
                }
            }
        }

        return [
            'success' => $expiresAt !== null,
            'domain' => $domain,
            'expires_at' => $expiresAt,
            'registrar' => $this->extractRegistrar($output),
            'raw_whois' => $output,
            'error' => $expiresAt ? null : 'Дата истечения не найдена в WHOIS',
        ];
    }

    protected function lookupWhoisCommand(string $domain): array
    {
        try {
            $process = new Process(['whois', $domain]);
            $process->setTimeout(12);
            $process->run();
            $output = trim($process->getOutput()."\n".$process->getErrorOutput());
        } catch (Throwable) {
            return $this->failure($domain, 'Команда whois недоступна');
        }

        if ($output === '') {
            return $this->failure($domain, 'Команда whois ничего не вернула');
        }

        $expiresAt = $this->extractExpiryDate($output);

        return [
            'success' => $expiresAt !== null,
            'domain' => $domain,
            'expires_at' => $expiresAt,
            'registrar' => $this->extractRegistrar($output),
            'raw_whois' => $output,
            'error' => $expiresAt ? null : 'Дата истечения не найдена в WHOIS',
        ];
    }

    protected function queryWhois(string $server, string $query): ?string
    {
        $server = strtolower(trim($server));
        $server = preg_replace('#^[a-z]+://#i', '', $server) ?? $server;
        $server = explode('/', $server)[0];
        $server = explode(':', $server)[0];

        if (! preg_match('/^[a-z0-9.-]+$/', $server)) {
            return null;
        }

        $ips = @gethostbynamel($server);

        if (! is_array($ips) || $ips === []) {
            return null;
        }

        $socket = @fsockopen($ips[0], 43, $errno, $errstr, 8);

        if (! $socket) {
            return null;
        }

        stream_set_timeout($socket, 8);
        fwrite($socket, $query."\r\n");

        $output = '';

        while (! feof($socket)) {
            $chunk = fread($socket, 8192);

            if (! is_string($chunk) || $chunk === '') {
                break;
            }

            $output .= $chunk;

            if (strlen($output) > 262144) {
                break;
            }
        }

        fclose($socket);

        $output = trim($output);

        return $output === '' ? null : $output;
    }

    protected function lookupRdap(string $domain): array
    {
        $ascii = $this->toAscii($domain);
        $urls = [];

        $baseUrl = $this->rdapBaseUrl($ascii);
        if ($baseUrl) {
            $urls[] = $baseUrl.'domain/'.rawurlencode($ascii);
        }

        $urls[] = 'https://rdap.org/domain/'.rawurlencode($ascii);

        $lastError = 'RDAP lookup failed';
        $lastRaw = null;

        foreach (array_unique($urls) as $url) {
            try {
                $response = $this->http()
                    ->accept('application/rdap+json, application/json')
                    ->get($url);

                if (! $response->successful()) {
                    $lastError = 'RDAP request failed with HTTP '.$response->status();

                    continue;
                }

                $data = $response->json();

                if (! is_array($data) || ($data['objectClassName'] ?? null) !== 'domain') {
                    $lastError = 'RDAP returned an unexpected payload';

                    continue;
                }

                $expiresAt = $this->extractRdapExpiry($data);
                $raw = $this->formatRdapAsWhois($data, $url);
                $lastRaw = $raw;

                if (! $expiresAt) {
                    $lastError = 'Дата истечения не найдена в RDAP';

                    continue;
                }

                return [
                    'success' => true,
                    'domain' => $domain,
                    'expires_at' => $expiresAt,
                    'registrar' => $this->extractRdapRegistrar($data),
                    'raw_whois' => $raw,
                    'error' => null,
                ];
            } catch (Throwable $e) {
                $lastError = 'RDAP request failed: '.$e->getMessage();
            }
        }

        return [
            'success' => false,
            'domain' => $domain,
            'expires_at' => null,
            'registrar' => null,
            'raw_whois' => $lastRaw,
            'error' => $lastError,
        ];
    }

    protected function http(): PendingRequest
    {
        return Http::timeout(20)
            ->connectTimeout(8)
            ->withOptions([
                'force_ip_resolve' => 'v4',
            ]);
    }

    protected function rdapBaseUrl(string $domain): ?string
    {
        $map = $this->rdapBootstrapMap();
        $labels = explode('.', $domain);

        for ($i = 1; $i < count($labels); $i++) {
            $suffix = implode('.', array_slice($labels, $i));

            if (isset($map[$suffix])) {
                return $map[$suffix];
            }
        }

        return null;
    }

    protected function whoisServer(string $domain): ?string
    {
        $map = $this->whoisServerMap();
        $labels = explode('.', $domain);

        for ($i = 1; $i < count($labels); $i++) {
            $suffix = implode('.', array_slice($labels, $i));

            if (isset($map[$suffix])) {
                return $map[$suffix];
            }
        }

        return null;
    }

    /**
     * @return array<string, string>
     */
    protected function rdapBootstrapMap(): array
    {
        return $this->rememberMap('rdap_dns_bootstrap_map', fn () => $this->fetchRdapBootstrapMap());
    }

    /**
     * @return array<string, string>
     */
    protected function whoisServerMap(): array
    {
        return $this->rememberMap('iana_tld_whois_servers', fn () => $this->fetchWhoisServerMap());
    }

    /**
     * @param  callable(): array<string, string>  $fetch
     * @return array<string, string>
     */
    protected function rememberMap(string $key, callable $fetch): array
    {
        try {
            $cached = Cache::get($key);

            if (is_array($cached) && $cached !== []) {
                return $cached;
            }
        } catch (Throwable) {
            //
        }

        try {
            $map = $fetch();
        } catch (Throwable) {
            return [];
        }

        if ($map === []) {
            return [];
        }

        try {
            Cache::put($key, $map, now()->addDay());
        } catch (Throwable) {
            //
        }

        return $map;
    }

    /**
     * @return array<string, string>
     */
    protected function fetchRdapBootstrapMap(): array
    {
        $response = $this->http()->get('https://data.iana.org/rdap/dns.json');

        if (! $response->successful()) {
            return [];
        }

        $map = [];

        foreach ($response->json('services') ?? [] as $service) {
            $url = rtrim((string) ($service[1][0] ?? ''), '/').'/';

            if ($url === '/') {
                continue;
            }

            foreach ($service[0] ?? [] as $tld) {
                $map[strtolower((string) $tld)] = $url;
            }
        }

        return $map;
    }

    /**
     * @return array<string, string>
     */
    protected function fetchWhoisServerMap(): array
    {
        $response = $this->http()->timeout(30)->get('https://data.iana.org/TLD/v1/tlds.json');

        if (! $response->successful()) {
            return [];
        }

        $map = [];

        foreach ($response->json('domains') ?? [] as $row) {
            if (! is_array($row)) {
                continue;
            }

            $name = strtolower(ltrim((string) ($row['name'] ?? ''), '.'));
            $server = strtolower(trim((string) ($row['whois_server'] ?? '')));

            if ($name === '' || $server === '' || ! preg_match('/^[a-z0-9.-]+$/', $server)) {
                continue;
            }

            $map[$name] = $server;
        }

        return $map;
    }

    protected function extractRdapExpiry(array $data): ?Carbon
    {
        foreach ($data['events'] ?? [] as $event) {
            if (($event['eventAction'] ?? '') !== 'expiration' || empty($event['eventDate'])) {
                continue;
            }

            try {
                return Carbon::parse($event['eventDate']);
            } catch (Throwable) {
                continue;
            }
        }

        return null;
    }

    protected function extractRdapRegistrar(array $data): ?string
    {
        foreach ($data['entities'] ?? [] as $entity) {
            if (! in_array('registrar', $entity['roles'] ?? [], true)) {
                continue;
            }

            $name = $this->vcardFullName($entity);

            if ($name) {
                return Str::of($name)->limit(255, '')->toString();
            }
        }

        return null;
    }

    protected function vcardFullName(array $entity): ?string
    {
        foreach ($entity['vcardArray'][1] ?? [] as $property) {
            if (($property[0] ?? null) === 'fn' && filled($property[3] ?? null)) {
                return trim((string) $property[3]);
            }
        }

        return null;
    }

    protected function formatRdapAsWhois(array $data, string $sourceUrl): string
    {
        $lines = [
            'Domain Name: '.($data['ldhName'] ?? $data['unicodeName'] ?? ''),
        ];

        foreach ($data['events'] ?? [] as $event) {
            $date = $event['eventDate'] ?? null;
            $action = $event['eventAction'] ?? '';

            if (! $date) {
                continue;
            }

            $label = match ($action) {
                'expiration' => 'Registry Expiry Date',
                'registration' => 'Creation Date',
                'last changed' => 'Updated Date',
                default => null,
            };

            if ($label) {
                $lines[] = $label.': '.$date;
            }
        }

        $registrar = $this->extractRdapRegistrar($data);
        if ($registrar) {
            $lines[] = 'Registrar: '.$registrar;
        }

        foreach ($data['status'] ?? [] as $status) {
            $lines[] = 'Domain Status: '.$status;
        }

        foreach ($data['nameservers'] ?? [] as $nameserver) {
            if (! empty($nameserver['ldhName'])) {
                $lines[] = 'Name Server: '.$nameserver['ldhName'];
            }
        }

        $lines[] = 'Source: RDAP ('.$sourceUrl.')';

        return implode("\n", $lines);
    }

    protected function extractExpiryDate(string $text): ?Carbon
    {
        $patterns = [
            '/Registry Expiry Date:\s*(.+)/i',
            '/Registrar Registration Expiration Date:\s*(.+)/i',
            '/Expiration Date:\s*(.+)/i',
            '/Expiry Date:\s*(.+)/i',
            '/Domain expires:\s*(.+)/i',
            '/paid-till:\s*(.+)/i',
            '/renewal date:\s*(.+)/i',
            '/expires:\s*(.+)/i',
            '/expire:\s*(.+)/i',
        ];

        foreach ($patterns as $pattern) {
            if (! preg_match($pattern, $text, $matches)) {
                continue;
            }

            $value = trim($matches[1]);
            $value = preg_replace('/\s+UTC$/i', '', $value) ?? $value;
            $value = preg_replace('/\s+\(.*\)$/', '', $value) ?? $value;
            $value = preg_replace('/^(\d{4})\.(\d{2})\.(\d{2})/', '$1-$2-$3', $value) ?? $value;

            try {
                return Carbon::parse($value);
            } catch (Throwable) {
                continue;
            }
        }

        return null;
    }

    protected function extractReferralServer(string $text): ?string
    {
        $patterns = [
            '/Registrar WHOIS Server:\s*(\S+)/i',
            '/ReferralServer:\s*(?:[a-z]+:\/\/)?([^:\s]+)/i',
            '/^refer:\s*(\S+)/im',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text, $matches)) {
                return strtolower(trim($matches[1], " \t.>"));
            }
        }

        return null;
    }

    protected function extractRegistrar(string $text): ?string
    {
        $patterns = [
            '/Registrar:\s*(.+)/i',
            '/registrar:\s*(.+)/i',
            '/Sponsoring Registrar:\s*(.+)/i',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text, $matches)) {
                return Str::of(trim($matches[1]))->limit(255, '')->toString();
            }
        }

        return null;
    }

    /**
     * @return array{success: bool, domain: string, expires_at: null, registrar: null, raw_whois: null, error: string}
     */
    protected function failure(string $domain, string $error): array
    {
        return [
            'success' => false,
            'domain' => $domain,
            'expires_at' => null,
            'registrar' => null,
            'raw_whois' => null,
            'error' => $error,
        ];
    }

    protected function normalizeDomain(string $domain): string
    {
        $domain = strtolower(trim($domain));
        $domain = preg_replace('#^https?://#i', '', $domain) ?? $domain;
        $domain = explode('/', $domain)[0];
        $domain = explode('?', $domain)[0];

        return rtrim($domain, '.');
    }

    protected function toAscii(string $domain): string
    {
        if (function_exists('idn_to_ascii')) {
            $ascii = idn_to_ascii($domain, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);

            if (is_string($ascii) && $ascii !== '') {
                return strtolower($ascii);
            }
        }

        return $domain;
    }
}
