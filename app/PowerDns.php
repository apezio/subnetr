<?php
declare(strict_types=1);

namespace App;

use RuntimeException;

/**
 * Minimal PowerDNS HTTP API client — just the calls bin/dns-ptr-cleanup.php needs.
 * Zero dependencies: vanilla curl, matching the project's no-Composer convention.
 *
 * Construct from the config/powerdns.php array. Every call throws RuntimeException on a
 * transport error or non-2xx response (message carries the status code and body), so the
 * caller can fail a subnet without clearing its queue flag.
 */
final class PowerDns
{
    private string $apiUrl;
    private string $apiKey;
    private string $serverId;
    private bool $verifyTls;
    private int $timeout;

    /** @param array<string,mixed> $cfg */
    public function __construct(array $cfg)
    {
        $apiUrl = rtrim((string) ($cfg['api_url'] ?? ''), '/');
        $apiKey = (string) ($cfg['api_key'] ?? '');
        if ($apiUrl === '' || $apiKey === '' || $apiKey === 'CHANGE_ME') {
            throw new RuntimeException('powerdns config: api_url and api_key are required');
        }
        $this->apiUrl    = $apiUrl;
        $this->apiKey    = $apiKey;
        $this->serverId  = (string) ($cfg['server_id'] ?? 'localhost');
        $this->verifyTls = (bool) ($cfg['verify_tls'] ?? true);
        $this->timeout   = (int) ($cfg['timeout'] ?? 10);
    }

    /**
     * All zones on the server. Each element is the PowerDNS zone object; the fields we
     * use are 'id' (the canonical zone id, e.g. "0.168.192.in-addr.arpa.") and 'name'.
     *
     * @return list<array<string,mixed>>
     */
    public function listZones(): array
    {
        $zones = $this->request('GET', "/api/v1/servers/{$this->serverId}/zones");
        return is_array($zones) ? $zones : [];
    }

    /**
     * The rrsets of a single zone. PowerDNS returns the full zone object; we hand back
     * its 'rrsets' list (each has 'name', 'type', 'records', ...).
     *
     * @return list<array<string,mixed>>
     */
    public function getZoneRrsets(string $zoneId): array
    {
        $zone = $this->request('GET', "/api/v1/servers/{$this->serverId}/zones/" . rawurlencode($zoneId));
        $rrsets = is_array($zone) && isset($zone['rrsets']) && is_array($zone['rrsets']) ? $zone['rrsets'] : [];
        return $rrsets;
    }

    /**
     * Delete whole PTR rrsets by owner name (one changetype=DELETE per name). A no-op for
     * an empty list. PowerDNS rebuilds zone metadata automatically on PATCH.
     *
     * @param list<string> $names fully-qualified PTR owner names (trailing dot)
     */
    public function deleteRrsets(string $zoneId, array $names): void
    {
        if ($names === []) {
            return;
        }
        $rrsets = [];
        foreach ($names as $name) {
            $rrsets[] = ['name' => $name, 'type' => 'PTR', 'changetype' => 'DELETE'];
        }
        $this->request(
            'PATCH',
            "/api/v1/servers/{$this->serverId}/zones/" . rawurlencode($zoneId),
            ['rrsets' => $rrsets]
        );
    }

    /**
     * Perform one API request. Returns the decoded JSON body (or null for an empty 204),
     * throws on transport failure or any non-2xx status.
     *
     * @param array<string,mixed>|null $body
     * @return mixed
     */
    private function request(string $method, string $path, ?array $body = null)
    {
        $ch = curl_init($this->apiUrl . $path);
        if ($ch === false) {
            throw new RuntimeException('powerdns: curl_init failed');
        }
        $headers = [
            'X-API-Key: ' . $this->apiKey,
            'Accept: application/json',
        ];
        $opts = [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => $this->timeout,
            CURLOPT_TIMEOUT        => $this->timeout,
            CURLOPT_SSL_VERIFYPEER => $this->verifyTls,
            CURLOPT_SSL_VERIFYHOST => $this->verifyTls ? 2 : 0,
        ];
        if ($body !== null) {
            $json = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $opts[CURLOPT_POSTFIELDS] = $json;
            $headers[] = 'Content-Type: application/json';
        }
        $opts[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $opts);

        $resp = curl_exec($ch);
        if ($resp === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new RuntimeException("powerdns: $method $path transport error: $err");
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($status < 200 || $status >= 300) {
            $snippet = is_string($resp) ? substr($resp, 0, 500) : '';
            throw new RuntimeException("powerdns: $method $path returned HTTP $status: $snippet");
        }
        if (!is_string($resp) || $resp === '') {
            return null;                                     // 204 No Content (PATCH success)
        }
        $decoded = json_decode($resp, true);
        if ($decoded === null && json_last_error() !== JSON_ERROR_NONE) {
            throw new RuntimeException("powerdns: $method $path returned invalid JSON");
        }
        return $decoded;
    }
}
