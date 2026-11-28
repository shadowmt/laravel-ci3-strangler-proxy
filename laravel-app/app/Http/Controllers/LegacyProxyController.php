<?php

namespace App\Http\Controllers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Http;

class LegacyProxyController extends Controller
{
    // ホップ単位のヘッダー（RFC 7230 §6.1）と、フロント側で再生成するIDヘッダーを除外する。
    // 'front' はPoCの規約でプロキシ経由を示すために予約しているマーカーヘッダー。
    // host は除外し、HTTPクライアントに転送先URLから設定させる。CodeIgniter は Host から base_url を自動判定し、
    // Host が転送先のものである場合にのみ、正しいURIプレフィックスを取り除くため。
    private const REQUEST_HEADERS_TO_STRIP = [
        'host',
        'content-length',
        'accept-encoding',
        'connection',
        'transfer-encoding',
        'upgrade',
        'keep-alive',
        'front',
        // 受信した転送ヘッダーを取り除き、クライアント指定値をそのまま信頼・複製せず、このプロキシで組み立て直す。
        'x-forwarded-host',
        'x-forwarded-proto',
        'x-forwarded-for',
    ];

    // 再送してはならないレスポンスヘッダー：ホップ単位のもの、および長さ・エンコーディングの情報。
    // HTTPクライアントが圧縮された上流レスポンス本文を透過的に展開し、フレームワークが実際に送る本文から
    // Content-Length を再計算するため。
    private const RESPONSE_HEADERS_TO_STRIP = [
        'connection',
        'keep-alive',
        'transfer-encoding',
        'upgrade',
        'content-encoding',
        'content-length',
    ];

    public function forward(Request $request, string $any = ''): HttpResponse
    {
        // ここで一度だけ解決する。署名対象はバックエンドが実際に受け取るパスであり、署名値と転送値の不一致を防ぐ。
        $upstreamPath = $this->upstreamPath($any);

        try {
            $upstream = Http::withHeaders($this->upstreamRequestHeaders($request, $upstreamPath))
                // プロキシ自身はリダイレクトを追わず、クライアントにそのまま返す。また、上流の4xx/5xxを
                // 例外にせず、そのまま転送する。
                ->withOptions(['allow_redirects' => false, 'http_errors' => false])
                ->timeout(30)
                ->send($request->method(), $this->targetUrl($upstreamPath, $request), $this->upstreamBodyOption($request));
        } catch (ConnectionException $exception) {
            report($exception);

            return response('The legacy application is unreachable.', 502);
        }

        return response($upstream->body(), $upstream->status())
            ->withHeaders($this->upstreamResponseHeaders($upstream));
    }

    /**
     * /legacy/<path> はレガシーアプリのルートにマウントされるため、転送前にプレフィックスを取り除く。
     * "/legacy/" をそのまま転送すると、CodeIgniter は "legacy" コントローラーにルーティングし、
     * 本来のトップページではなく404を返す。
     */
    private function targetUrl(string $path, Request $request): string
    {
        // 環境変数から直接読む。compose が同じ値を実際の環境変数として注入し、PoCイメージでは
        // config:cache を実行しないため、P0では設定ファイルを介する必要がない。
        $base = rtrim((string) env('LEGACY_CI3_URL', 'http://legacy-ci3:80'), '/');
        $query = $request->getQueryString();

        return $base.$path.($query === null || $query === '' ? '' : '?'.$query);
    }

    /**
     * クエリ文字列を除いた、バックエンドが受け取るパス。例：/legacy/orders -> /orders。
     *
     * 署名対象となる文字列そのものであり、意図的にプレフィックスを*取り除いた*パスを使う。
     * バックエンドの Proxy_auth は $_SERVER['REQUEST_URI'] から同じパスを再計算するため、/legacy
     * マウントプレフィックスを知る必要がない。プレフィックス付きパスに署名すると、バックエンド側の再計算が
     * フロントエンドのルーティング詳細に依存してしまう。
     */
    private function upstreamPath(string $any): string
    {
        return '/'.ltrim($any, '/');
    }

    /**
     * @return array<string, string|array<int, string>>
     */
    private function upstreamRequestHeaders(Request $request, string $upstreamPath): array
    {
        $headers = [];

        foreach ($request->headers->all() as $name => $values) {
            $name = strtolower($name);

            if ($this->shouldStripRequestHeader($name)) {
                continue;
            }

            $headers[$name] = count($values) === 1 ? $values[0] : implode(', ', $values);
        }

        $clientChain = $request->header('X-Forwarded-For');

        // 運用者が指定する値であり、クライアントからは導出しない。getHttpHost() はクライアント指定の Host ヘッダーを
        // 返し、legacy-ci3-app/forwarded_host.php は x-forwarded-host を $_SERVER['HTTP_HOST'] に設定する
        // （CI3には標準対応がない）。そのため、Host偽装を許すとレガシーページが生成するすべての base_url()/site_url()
        // に影響する。このヘッダーをバックエンドが信頼できるのは、REQUEST_HEADERS_TO_STRIP がクライアント由来の
        // x-forwarded-host を除去し、このフロントだけが設定するため。host[:port] のポートを維持しないと、
        // PoCの公開先 http://localhost:<FRONT_HTTP_PORT>/ ではなく http://localhost/ が base_url() に設定される。
        // 未設定または空の場合は localhost:$FRONT_HTTP_PORT にフォールバックする（compose から1段だけ引き継ぐ）。
        $headers['x-forwarded-host'] = (string) (env('PROXY_PUBLIC_HOST') ?: 'localhost:'.env('FRONT_HTTP_PORT', '8000'));
        $headers['x-forwarded-proto'] = $request->getScheme();
        $headers['x-forwarded-for'] = $clientChain === null
            ? (string) $request->ip()
            : $clientChain.', '.$request->ip();

        // サニタイズ後にのみ追加するため、以下の値はフロント自身が設定したものであり、クライアントは関与できない
        // （shouldStripRequestHeader() の x-proxy- 条件を参照）。
        return $headers + $this->identityHeaders($request, $upstreamPath);
    }

    private function shouldStripRequestHeader(string $name): bool
    {
        // フロントが署名するIDヘッダーをクライアントが偽装できないよう、'x-proxy-' を除外する。
        // バックエンドはまさにこれらのヘッダーを信頼するため、未サニタイズのまま通すと、
        // X-Proxy-Role: admin を設定した任意のクライアントに管理者アクセスを与えてしまう。
        return in_array($name, self::REQUEST_HEADERS_TO_STRIP, true)
            || str_starts_with($name, 'proxy-')
            || str_starts_with($name, 'x-proxy-');
    }

    /**
     * ログイン済みユーザーのID情報をレガシーアプリに伝える。セッションストアを共有せず、
     * Host ヘッダーを秘密情報なしで信頼することもなく、バックエンドが検証できる形式にする。
     *
     * 署名には、バックエンドが処理に使う全フィールド（メソッドとリクエストパスを含む）を含める。
     * GET /orders 用の署名を POST /orders として再利用したり、別画面に使ったりすることはできず、
     * 以下のヘッダーを変更すると署名が無効になる。タイムスタンプで署名の有効期間を制限し
     * （Proxy_auth は60秒より古いものを拒否する）。
     *
     * @return array<string, string>
     */
    private function identityHeaders(Request $request, string $upstreamPath): array
    {
        $userId = (string) $request->session()->get('user_id');
        $role = (string) $request->session()->get('role');
        $timestamp = (string) time();

        $payload = implode('|', [$userId, $role, $timestamp, $request->method(), $upstreamPath]);

        return [
            'x-proxy-user-id' => $userId,
            'x-proxy-role' => $role,
            'x-proxy-timestamp' => $timestamp,
            'x-proxy-signature' => hash_hmac('sha256', $payload, $this->sharedSecret()),
        ];
    }

    private function sharedSecret(): string
    {
        // compose 経由でバックエンドと共有する（両サービスの環境変数に同じ値を設定）。
        // デフォルト値はPoCをそのまま起動できるようにするためだけのもの。.env.example では変更を促している。
        return (string) env('PROXY_SHARED_SECRET', 'poc-super-secret-change-me');
    }

    /**
     * @return array<string, mixed>
     */
    private function upstreamBodyOption(Request $request): array
    {
        // 生バイト列のまま転送する。Laravelのリクエスト層を通してペイロードを再シリアライズせず、
        // レガシー向けフォームの POST/PUT でブラウザーが送った本文と Content-Type をそのまま維持する。
        if (in_array($request->method(), ['GET', 'HEAD'], true)) {
            return [];
        }

        return ['body' => $request->getContent()];
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function upstreamResponseHeaders(Response $upstream): array
    {
        $headers = [];

        foreach ($upstream->headers() as $name => $values) {
            if (in_array(strtolower($name), self::RESPONSE_HEADERS_TO_STRIP, true)) {
                continue;
            }

            // 意図的に値を配列のまま Symfony のヘッダーバッグに渡す。ヘッダーバッグは要素ごとに1行を出力するため、
            // 複数の Set-Cookie ヘッダーを正しく再送できる。implode() で結合するとCookieが壊れてしまう。
            $headers[$name] = array_values($values);
        }

        return $headers;
    }
}
