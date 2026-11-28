<?php

declare(strict_types=1);

/*
 * バックエンド認証プローブ。フロントコンテナーの内部から実行する。
 *   podman exec laravel-front php /var/www/html/tests/sign_probe.php <mode>
 *
 * http://legacy-ci3/orders に直接アクセスする。つまり意図的にフロントの認証ゲートとヘッダーサニタイズを迂回する。
 * これにより失敗モードを切り分けて観測できる。偽造リクエストと認証済みレガシー画面の間にあるのは
 * Proxy_auth の署名検証だけとなるため、以下の各モードではフロントが送る値のうち1項目だけを変更する。
 *
 *   valid         正しい署名と有効なタイムスタンプ                         -> 200を期待
 *   badsig        署名を置き換える                                           -> 403を期待
 *   replay        有効な署名だがタイムスタンプは120秒前                     -> 403を期待
 *   tamperedrole  role=admin に対して署名した後、ヘッダーを                 -> 403を期待
 *                 superadmin に書き換える（ペイロードと不一致）
 *   noheaders     X-Proxy-* ヘッダーを一切付けない                           -> 401を期待
 *   rawcookie     署名と目印用 ci_session Cookie を付けて、バックエンドへ直接と
 *                 フロント経由の両方で送信する                              -> バックエンドが目印をバイト単位で返す
 *
 * ペイロードの形式（user_id|role|timestamp|METHOD|path）はここで手作業で再現する。プローブの目的は
 * 実装コードを再利用することではなく、契約そのものを検証すること。
 */

const BACKEND_URL = 'http://legacy-ci3/orders';
const FRONT_URL = 'http://localhost';           // このコンテナー自身のApache（ポート80）
const SIGNED_PATH = '/orders';                  // バックエンドが受け取るパス（プレフィックスは除去済み）
const SENTINEL_NAME = 'ci_session';
const SENTINEL_VALUE = '0neSentin3lCookieValu3ForFidelity';

$mode = $argv[1] ?? 'valid';

$secret = getenv('PROXY_SHARED_SECRET');
$secret = $secret === false ? 'poc-super-secret-change-me' : $secret;

/**
 * フロントが送信するものと同じヘッダーを作成する。各モードで意図的に1つだけ不正な値を設定する。
 */
function identityHeaders(string $mode, string $secret): array
{
    $userId = '1';
    $role = 'admin';
    // 'replay' は古いタイムスタンプに対して実際に有効な署名を作る。HMACではなく有効期間だけが不正となる。
    // これにより、取得済みリクエストの再利用と偽造を区別できる。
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
        // 署名後に*変更*する。署名は引き続き role=admin を保証するため、受信したヘッダーからのバックエンド側の
        // 再計算は失敗する。フロントのサニタイズが保護するヘッダーを、その保護なしでここで検証する。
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

    // 経路1：バックエンドへ直接。ci_session Cookie を受け取ったときのバックエンドの動作を確認する。
    $direct = send(BACKEND_URL, identityHeaders('valid', $secret), $sentinel);

    // 経路2：同じ目印をフロント経由で送る。認証ゲートを通過するにはフロントセッションが必要なので、先にログインする。
    // Origin と X-Requested-With で CrossOriginGuard の条件を満たす。/login は ValidateCsrfToken ではなく
    // このミドルウェアで保護されるため、LaravelのCSRFトークンは不要。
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

    // フロントは目印を変更せず転送する必要がある。Laravelは ci_session Cookie を復号せず
    // （bootstrap/app.php: encryptCookies(except: ['ci_session'])）、プロキシも Cookie ヘッダーをそのまま再送する。
    // したがって、バックエンドが返す ci_session_received は sentinel_sent と一致しなければならない。
    report('rawcookie/through-front', send(
        FRONT_URL.'/legacy/orders',
        [],
        $frontCookie === '' ? $sentinel : $frontCookie.'; '.$sentinel
    ));
    report('rawcookie/direct-to-backend', $direct);

    exit(0);
}

report($mode, send(BACKEND_URL, identityHeaders($mode, $secret)));
