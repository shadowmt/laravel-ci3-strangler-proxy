<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Strangler-Fig PoC のフロント側認証機能。
 *
 * ユーザーストアもガードも持たず、ID情報の参照元は config/auth_poc.php、権限の根拠はセッションのみです。
 * 後続のリクエストでレガシー側に伝える訪問者情報は、すべてこの3つのセッションキーから導出されます
 * （LegacyProxyController が X-Proxy-* ヘッダーに署名します）。そのため、ここでは「セッション内の
 * user_id と role」を超える認証モデルは必要ありません。
 */
class AuthController extends Controller
{
    public function showLogin(): View
    {
        return view('auth.login');
    }

    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'user' => 'required|string',
            'password' => 'required|string',
        ]);

        foreach ((array) config('auth_poc.users') as $userId => $account) {
            // どちらの比較も時間差が生じないようにする。テーブルはPoC用の平文データ（auth_poc.php参照）だが、
            // hash_equals を使うことで、実運用でも採用する比較処理の経路をここで確認できる。
            if (! hash_equals($account['user'], $credentials['user'])
                || ! hash_equals($account['password'], $credentials['password'])) {
                continue;
            }

            // セッション固定攻撃への対策：権限が変わるタイミングで新しいIDを発行し、以降のプロキシリクエストでは
            // 下記3つのキーだけを情報源として使う。
            $request->session()->regenerate();
            $request->session()->put([
                'user_id' => (int) $userId,
                'username' => $account['user'],
                'role' => $account['role'],
            ]);

            return redirect('/dashboard');
        }

        return redirect('/login')->withErrors(['user' => 'Unknown user or password.']);
    }

    public function logout(Request $request): RedirectResponse
    {
        // 構造的なログアウト：フロントのセッションが破棄されると、プロキシはリクエストに署名しなくなり、
        // EnsureFrontSession がレガシーへのマウントを拒否する。バックエンドに失効用エンドポイントは不要で、
        // 通知も送らない。それがこの設計の要点。
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/login');
    }

    public function dashboard(Request $request): View
    {
        return view('auth.dashboard', [
            'userId' => $request->session()->get('user_id'),
            'username' => $request->session()->get('username'),
            'role' => $request->session()->get('role'),
        ]);
    }
}
