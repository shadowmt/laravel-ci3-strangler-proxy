<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\LegacyProxyController;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// 認証の垂直スライス（DBなし）：フロントがセッションを所有し、それに伴い権限も管理する。
// Laravel は登録順にルートを照合するため、これらは意図的にプロキシマウントより先に登録する。
// マウントを先に登録すると、/login、/logout、/dashboard がプロキシ側に捕捉されてしまう。
Route::get('/login', [AuthController::class, 'showLogin']);
Route::post('/login', [AuthController::class, 'login'])->middleware('cross.origin');
Route::post('/logout', [AuthController::class, 'logout'])->middleware('cross.origin');
Route::get('/dashboard', [AuthController::class, 'dashboard'])->middleware('front.session');

// Stranglerマウントは /legacy プレフィックスに限定し、最後に登録する。
// 広範囲のキャッチオールである次のルートは、
//   Route::any('/{any}', [LegacyProxyController::class, 'forward'])->where('any', '.*');
// 意図的に使用しない。認証ルートより前に登録するとそれらを捕捉し、最後に登録すると未一致URLすべてが
// 気付かないうちにレガシー側の404になる。本番のStrangler構成では最終的にプロキシを最後かつ最も広い範囲に
// マウントするが、このPoCでは /legacy を明示して境界を監査可能に保つ。末尾スラッシュの有無にかかわらず
// リダイレクトせず直接処理する。ビルド時に public/.htaccess を修正して、スケルトンの末尾スラッシュによる
// 301リダイレクトがプロキシプレフィックスを除外するようにし、/legacy/ もLaravelに到達させる。
//
// FIX-1：プロキシルートでは 'web' グループ全体を維持する。P0では EncryptCookies、
// AddQueuedCookiesToResponse、StartSession、ShareErrorsFromSession、ValidateCsrfToken を除外していたが、
// StartSession を外すと $request->session() も利用できず、プロキシはログインユーザーを判定できないため、
// 認証ゲートが成立しなかった。Cookieの透過性は bootstrap/app.php の encryptCookies(except: ['ci_session']) で
// 必要な箇所だけを除外して実現する。これによりCodeIgniterのCookieを保護しつつ、StartSession、
// ShareErrorsFromSession、キュー済みCookieは他のルートと同様にここでも動作する
// （フロントの laravel_session とレガシー側の ci_session は併存する）。
//
// ルート単位で引き続き除外するミドルウェアは ValidateCsrfToken のみ。validateCsrfTokens(except: ['legacy','legacy/*'])
// による除外と重複するが、二重のルート単位保証として残す。CodeIgniter独自のトークンを含みLaravelのトークンを
// 含まないレガシーフォームのPOSTが、バックエンド到達前にLaravelから419で応答されることを防ぐ。
// この透過性が必要なのはPOST/PUT、つまりこのルートが転送するメソッドに限られる。
const PROXY_WEB_MIDDLEWARE_EXCLUDED = [
    ValidateCsrfToken::class,
];

Route::any('/legacy', [LegacyProxyController::class, 'forward'])
    ->middleware('front.session')
    ->withoutMiddleware(PROXY_WEB_MIDDLEWARE_EXCLUDED);
Route::any('/legacy/{any}', [LegacyProxyController::class, 'forward'])
    ->where('any', '.*')
    ->middleware('front.session')
    ->withoutMiddleware(PROXY_WEB_MIDDLEWARE_EXCLUDED);
