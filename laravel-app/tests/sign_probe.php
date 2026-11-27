<?php

declare(strict_types=1);

/*
 * Backend-auth probe, run from INSIDE the front container:
 *   podman exec laravel-front php /var/www/html/tests/sign_probe.php <mode>
 *
 * It talks to http://legacy-ci3/orders directly, i.e. it skips the front's auth gate and its
 * header sanitisation on purpose. That isolation is what makes the failure modes observable: the
 * only thing standing between a forged request and an authenticated legacy screen is Proxy_auth's
 * signature check, so each mode below varies exactly one field of what the front would have sent.
 *
 *   valid         correctly signed, fresh timestamp                 -> expect 200
 *   badsig        signature replaced                                -> expect 403
 *   replay        valid signature, timestamp 120s in the past       -> expect 403
 *   tamperedrole  signature valid for role=admin, header then       -> expect 403
 *                 rewritten to superadmin (payload no longer matches)
 *   noheaders     no X-Proxy-* headers at all                       -> expect 401
 *   rawcookie     signed + a sentinel ci_session cookie, sent both  -> the backend must echo the
 *                 direct to the backend and through the front       -> sentinel byte-for-byte
 *
 * The payload contract is reproduced here by hand (user_id|role|timestamp|METHOD|path) because the
 * probe's job is to test the contract, not to reuse the code that implements it.
 */

const BACKEND_URL = 'http://legacy-ci3/orders';
const FRONT_URL = 'http://localhost';           // this container's own Apache, port 80
const SIGNED_PATH = '/orders';                  // path the backend sees (prefix already stripped)
const SENTINEL_NAME = 'ci_session';
const SENTINEL_VALUE = '0neSentin3lCookieValu3ForFidelity';

$mode = $argv[1] ?? 'valid';

$secret = getenv('PROXY_SHARED_SECRET');
$secret = $secret === false ? 'poc-super-secret-change-me' : $secret;

/**
 * Headers exactly as the front would send them, with one deliberate defect per mode.
 */
function identityHeaders(string $mode, string $secret): array
{
    $userId = '1';
    $role = 'admin';
    // 'replay' mints a genuinely valid signature over an old timestamp: the HMAC is fine, only the
    // TTL is not. That is what separates a replay of a captured request from a forgery.
    $timestamp = (string) (time() - ($mode === 'replay' ? 120 : 0));

    $payload = implode('|', [$userId, $role, $timestamp, 'GET', SIGNED_PATH]);
    $signature = hash_hmac('sha256', $payload, $secret);

    if ($mode === 'badsig') {
        $signature = str_repeat('f', 64);
    }

    $headers = [
        'X-Proxy-User-Id' => $userId,
        'X-Proxy-Role' => $role,
        'X-Proxy-Timestamp' => $timestamp,
        'X-Proxy-Signature' => $signature,
    ];

    if ($mode === 'tamperedrole') {
        // Mutated *after* signing: the signature still attests role=admin, so the backend's
        // recomputation over the received headers must fail. This is the header the front's own
        // sanitisation protects, tested here without that protection.
        $headers['X-Proxy-Role'] = 'superadmin';
    }

    return $mode === 'noheaders' ? [] : $headers;
}

/**
 * @param  array<string,string>  $headers
 * @return array{status_line:string,status:int,headers:string,body:string}
 */
function send(string $url, array $headers, string $cookie = '', string $postBody = ''): array
{
    $lines = [];
    foreach ($headers as $name => $value) {
        $lines[] = $name.': '.$value;
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_HTTPHEADER => $lines,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 15,
    ]);

    if ($cookie !== '') {
        curl_setopt($ch, CURLOPT_COOKIE, $cookie);
    }

    if ($postBody !== '') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $postBody);
    }

    $response = curl_exec($ch);

    if ($response === false) {
        $error = curl_error($ch);
        curl_close($ch);

        return ['status_line' => 'CURL_ERROR '.$error, 'status' => 0, 'headers' => '', 'body' => ''];
    }

    $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);

    $rawHeaders = substr($response, 0, $headerSize);
    $statusLine = (string) strtok($rawHeaders, "\r\n");
    preg_match('#^HTTP/\S+\s+(\d{3})#', $statusLine, $matches);

    return [
        'status_line' => $statusLine,
        'status' => $matches[1] ?? 0,
        'headers' => $rawHeaders,
        'body' => substr($response, $headerSize),
    ];
}

function report(string $mode, array $response): void
{
    echo 'mode='.$mode."\n";
    echo 'status_line='.$response['status_line']."\n";
    echo 'status='.$response['status']."\n";
    echo "--- body ---\n".$response['body']."\n";
}

if ($mode === 'rawcookie') {
    $sentinel = SENTINEL_NAME.'='.SENTINEL_VALUE;

    // Leg 1: backend only -- shows what the backend receives when a ci_session cookie arrives.
    $direct = send(BACKEND_URL, identityHeaders('valid', $secret), $sentinel);

    // Leg 2: through the front, same sentinel. A front session is needed to get past the auth gate,
    // so log in first: Origin + X-Requested-With satisfy CrossOriginGuard, and no Laravel CSRF token
    // is expected because /login is guarded by that middleware instead of ValidateCsrfToken.
    $login = send(FRONT_URL.'/login', [
        'Origin' => FRONT_URL,
        'X-Requested-With' => 'XMLHttpRequest',
        'Content-Type' => 'application/x-www-form-urlencoded',
    ], '', 'user=alice&password=poc-alice');

    $frontCookie = '';
    foreach (preg_split('/\R/', $login['headers']) ?: [] as $line) {
        if (stripos($line, 'Set-Cookie:') === 0 && str_contains($line, 'laravel-session=')) {
            $frontCookie = explode(';', trim(substr($line, strlen('Set-Cookie:'))))[0];
            break;
        }
    }

    echo 'mode=rawcookie login_through_front_status='.$login['status']
        .' front_session_cookie='.($frontCookie === '' ? 'NONE' : 'obtained')."\n";
    echo 'sentinel_sent='.$sentinel."\n";

    // The front must forward the sentinel untouched: Laravel never decrypts a ci_session cookie
    // (bootstrap/app.php: encryptCookies(except: ['ci_session'])), and the proxy replays the Cookie
    // header verbatim -- so the ci_session_received the backend echoes must equal sentinel_sent.
    report('rawcookie/through-front', send(
        FRONT_URL.'/legacy/orders',
        [],
        $frontCookie === '' ? $sentinel : $frontCookie.'; '.$sentinel
    ));
    report('rawcookie/direct-to-backend', $direct);

    exit(0);
}

report($mode, send(BACKEND_URL, identityHeaders($mode, $secret)));
