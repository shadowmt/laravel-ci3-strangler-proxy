<?php

use App\Http\Middleware\CrossOriginGuard;
use App\Http\Middleware\EnsureFrontSession;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Laravel 12 には app/Http/Kernel.php がないため、エイリアスと 'web' グループはここで設定する。
        $middleware->alias([
            // プロキシ経由のレガシーマウントに対する認証ゲート。フロントセッションに user_id がなければ /login へ302で転送する。
            // 'web' グループ全体ではなく routes/web.php でルート単位に適用する。/login と公開ページには認証が不要なため。
            'front.session' => EnsureFrontSession::class,
            // 状態変更リクエストに対するCSRF代替手段（理由はクラスの説明を参照）。
            'cross.origin' => CrossOriginGuard::class,
        ]);

        // Cookieの透過性はミドルウェア全体を一括除外せず、必要な箇所だけを除外して実現する（FIX-1）。
        // プロキシルートでは 'web' グループ、特に StartSession を維持する必要がある。これがないと、
        // プロキシルートで $request->session() が null となり、認証処理で訪問者を識別できない。
        // 実際の問題は EncryptCookies がレガシーアプリの Set-Cookie 値を再暗号化することだけなので、
        // そのCookieのみを除外する。Laravel は受信した ci_session を復号せず、返送時にも暗号化しないため、
        // CodeIgniter のセッションCookieは往復してもバイト単位でそのまま維持される。
        $middleware->encryptCookies(except: [
            'ci_session',
        ]);

        // プロキシ経由のレガシーフォームPOSTにはCodeIgniter独自のCSRFトークンが含まれ、Laravelのトークンは含まれない。
        // そのため、プロキシプレフィックス以下はすべてLaravelのCSRF検証から除外する。
        // /login と /logout は別の理由で除外する。PoCではセッションを各リクエストで破棄するバックエンドに
        // セッション保存型トークンを適用できないため、トークン型CSRFを CrossOriginGuard（origin/referer と
        // X-Requested-With）で置き換えている。受け入れテストの A3/A6 では、LaravelトークンなしでこれらのルートにPOSTする。
        $middleware->validateCsrfTokens(except: [
            'legacy',
            'legacy/*',
            'login',
            'logout',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
