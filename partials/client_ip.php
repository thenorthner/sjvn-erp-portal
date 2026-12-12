<?php
/* The real client address and scheme behind a reverse proxy (load balancer, TLS terminator, WAF).

   SJVN_TRUSTED_PROXIES lists the proxies (IPs or CIDR ranges, comma separated), e.g. "10.20.0.5,10.20.1.0/24".
   Only when the request comes straight from one of them are its headers believed:
     X-Forwarded-For    read from the right, skipping trusted proxies; the first other valid address is the client
     X-Forwarded-Proto  "https" marks the request as HTTPS (Secure session cookie, HSTS)
   The client's address then replaces REMOTE_ADDR for every page, audit row and rate limit, and the proxy's own
   address is kept in SJVN_PROXY_ADDR. With the setting empty (the default) nothing changes: a client can never
   choose its own address by sending these headers. */

function sjvn_ip_in_range(string $ip, string $range): bool
{
    $range = trim($range);
    [$net, $bits] = array_pad(explode('/', $range, 2), 2, null);
    $a = @inet_pton($ip);
    $b = @inet_pton((string) $net);
    if ($a === false || $b === false || strlen($a) !== strlen($b)) return false;
    $max = strlen($a) * 8;
    $bits = $bits === null ? $max : (ctype_digit($bits) ? (int) $bits : -1);
    if ($bits < 0 || $bits > $max) return false;
    $bytes = intdiv($bits, 8);
    if (substr($a, 0, $bytes) !== substr($b, 0, $bytes)) return false;
    if ($bits % 8 === 0) return true;
    $mask = chr((0xFF << (8 - $bits % 8)) & 0xFF);
    return ($a[$bytes] & $mask) === ($b[$bytes] & $mask);
}

function sjvn_trusted_proxy(string $ip): bool
{
    $list = (string) getenv('SJVN_TRUSTED_PROXIES');
    if ($list === '' || $ip === '') return false;
    foreach (explode(',', $list) as $r) {
        if (trim($r) !== '' && sjvn_ip_in_range($ip, $r)) return true;
    }
    return false;
}

/** [client address, is https] for the current request; REMOTE_ADDR unchanged unless it is a trusted proxy. */
function sjvn_resolve_client(array $server): array
{
    $peer = (string) ($server['REMOTE_ADDR'] ?? '');
    $https = !empty($server['HTTPS']) && $server['HTTPS'] !== 'off';
    if (!sjvn_trusted_proxy($peer)) return [$peer, $https];
    $client = $peer;
    $hops = array_reverse(array_map('trim', explode(',', (string) ($server['HTTP_X_FORWARDED_FOR'] ?? ''))));
    foreach ($hops as $h) {
        if (filter_var($h, FILTER_VALIDATE_IP) === false) break;   // anything malformed: stop, keep the last good hop
        $client = $h;
        if (!sjvn_trusted_proxy($h)) break;
    }
    $proto = strtolower(trim((string) (array_reverse(explode(',', (string) ($server['HTTP_X_FORWARDED_PROTO'] ?? '')))[0] ?? '')));
    if ($proto === 'https') $https = true;
    return [$client, $https];
}

if (PHP_SAPI !== 'cli' || defined('SJVN_CLIENT_IP_TEST')) {
    if (!isset($_SERVER['SJVN_PROXY_ADDR'])) {
        $peer = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        [$client, $https] = sjvn_resolve_client($_SERVER);
        if ($client !== $peer) { $_SERVER['SJVN_PROXY_ADDR'] = $peer; $_SERVER['REMOTE_ADDR'] = $client; }
        if ($https && empty($_SERVER['HTTPS'])) $_SERVER['HTTPS'] = 'on';
    }
}
