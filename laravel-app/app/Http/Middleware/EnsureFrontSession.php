<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 適用されたすべてのルートを保護する認証ゲート（ミドルウェアエイリアス 'front.session'）。
 *
 * セッションを所有するフロントが権限も管理する。このリクエストのフロントセッションに user_id がなければ、
 * CodeIgniter には一切到達しない。これにより、ログアウトの伝播はバックエンドの協力を必要とせず構造的に実現される。
 * フロントセッションがなくなると、プロキシはその訪問者のリクエストに署名しなくなるため、レガシーアプリへの
 * 次のリクエストはバックエンドではなくフロントで拒否される（302 /login）。
 *
 * リクエストにこのゲートを適用するかどうかは、次の2つの規則で決まる。
 * - レガシーパスは config auth_poc.protected_legacy_paths に一致する場合のみ保護する。これにより、
 *   「MY_Controller を継承するコントローラーの画面だけを保護する」というバックエンドの規則と一致する。
 *   CI3 の welcome 画面を公開のままにすることで P0 のスモークテストを維持する。保護対象の画面に対しては
 *   バックエンド自身も401を返すため、これは保護の抜け穴ではない。
 * - レガシー以外のパスは常にゲートで保護する。このミドルウェアはルート単位で適用されるため、フロント側の
 *   ルートに付与することは、その画面にセッションが必要だというルート作成者の宣言となる
 *   （/dashboard を保護し、この動作はスモークテスト16で固定する）。
 *
 * ルートミドルウェアとして実行される。つまり 'web' グループの StartSession の後なので、セッションは常に存在する。
 */
class EnsureFrontSession
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($this->isProtectedPath($request) && $request->session()->get('user_id') === null) {
            return redirect('/login');
        }

        return $next($request);
    }

    /**
     * レガシー以外のパスは宣言によってゲートを適用する（クラスのDocBlock参照）。レガシーパスは設定済みの
     * プレフィックス一覧に従う。
     */
    private function isProtectedPath(Request $request): bool
    {
        $path = trim($request->path(), '/');

        if (!str_starts_with($path, 'legacy')) {
            return true;
        }

        return $this->isProtectedLegacyPath($path);
    }

    /**
     * 'legacy' マウント部分を取り除き、残りを保護対象一覧とプレフィックス照合する。
     * 'legacy' と 'legacy/' はどちらも '' となるため、保護対象ではない。
     */
    private function isProtectedLegacyPath(string $path): bool
    {
        $downstream = ltrim(substr($path, strlen('legacy')), '/');

        foreach ((array) config('auth_poc.protected_legacy_paths') as $prefix) {
            if ($downstream === $prefix || str_starts_with($downstream, $prefix.'/')) {
                return true;
            }
        }

        return false;
    }
}
