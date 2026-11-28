<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * フロント独自のエンドポイントにおける状態変更リクエストのためのCSRF代替手段。
 *
 * なぜCSRFトークンを使わないのか：従来の方式ではセッション内にトークンを保持し、送信時に
 * 突合します。このPoCにおけるバックエンドのセッションは「リクエストごとに破棄・再構築される」
 * （プロジェクション・パターンの設計）ため、セッション保持型トークン（CodeIgniter 3 独自の
 * csrf_protection）は、プロキシ経由のフォーム POST をまたいで生存する場所がありません。そのため、
 * ここでのトークン型 CSRF は単に不便というだけでなく、レガシー側において構造的に利用不可能です。
 * フロント自身のログイン／ログアウトエンドポイントも同様の理由から Laravel のトークン検証から
 * 除外されています（bootstrap/app.php）。
 *
 * 代替手段：状態を変更するリクエストは、以下のいずれかを満たす場合のみ受け入れられます。
 *   - ホストが本リクエストのホストと一致する Origin または Referer を含んでいる
 *   - X-Requested-With: XMLHttpRequest を含んでいる（攻撃者のクロスサイト <form> からは設定不可）
 * 同一オリジンからの <form> POST は Origin 単体で検証を通過します。ブラウザは同一オリジン宛てを含む
 * すべての POST 時に Origin を送信するため、JS は不要です。実際の攻撃経路となる単純なクロスサイト
 * フォーム POST のみが拒絶（403）されます。
 *
 * 完全なオリジンではなくホストのみを比較している理由：本PoCがプレーンな http で稼働しており、
 * フロントホストのみがこのアプリケーションを特定できる情報であるためです。TLS 環境へデプロイする際は、
 * スキーム＋ホスト＋ポート（scheme+host+port）へと検証を厳格化すべきです。
 *
 * 意図的な部分的一重化（冗長化）：プロキシされるすべての書き込み操作は、クロスサイトフォームでは
 * 偽造不可能な X-Proxy-Signature HMAC によってさらに追加認証されます。本ガードは、HMAC 署名が
 * 適用されないフロント自身のエンドポイント（/login, /logout）を保護しており、これら2層の組み合わせによって
 * 双方を包括的に防御します。
 */
class CrossOriginGuard
{
    public function handle(Request $request, Closure $next): Response
    {
        if (in_array($request->getMethod(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return $next($request);
        }

        if ($request->header('X-Requested-With') === 'XMLHttpRequest') {
            return $next($request);
        }

        foreach ([$request->header('Origin'), $request->header('Referer')] as $asserted) {
            if ($asserted !== null && $this->hostOf($asserted) === strtolower($request->getHost())) {
                return $next($request);
            }
        }

        return response('Cross-origin state-changing request rejected.', 403);
    }

    /**
     * 絶対URLの小文字化されたホスト部。値がURLでない場合はnull。
     */
    private function hostOf(string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);

        return $host === null ? null : strtolower($host);
    }
}
