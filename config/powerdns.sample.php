<?php
// Copy to config/powerdns.php (gitignored) and fill in api_key.
// Read directly by bin/dns-ptr-cleanup.php — not via App\Config (which only knows config.php).
return [
    // PowerDNS HTTP API base, no trailing slash. Use https:// if the API is behind TLS.
    'api_url'    => 'http://pdns.example.com:8081',
    // Sent as the X-API-Key header. Matches `api-key` in pdns.conf / the webserver config.
    'api_key'    => 'CHANGE_ME',
    // PowerDNS server id — almost always 'localhost' for a single-server install.
    'server_id'  => 'localhost',
    // Verify the TLS certificate when api_url is https. Leave true in production.
    'verify_tls' => true,
    // Per-request timeout in seconds.
    'timeout'    => 10,
];
