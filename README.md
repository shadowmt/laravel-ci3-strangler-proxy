# Strangler-Fig PoC — Laravel 12 が前面、CodeIgniter 3.1.13 が背後

English version: [README.en.md](README.en.md)

Laravel をフロントに配置し、背後の CodeIgniter 3 レガシーアプリを引き続き利用しながら、段階的に移行する構成を示す 2 コンテナの PoC（概念実証）です。
`laravel-front`（Laravel 12）がログインとセッション、そしてすべての権限を持ち、`/legacy` は本物の CodeIgniter
3.1.13 アプリ（`legacy-ci3`）にリバースプロキシされます。`legacy-ci3` は**ホスト側ポートを公開しません**。
フロントの検証を HMAC で自ら確認します。保護されたレガシー画面（`controllers/Orders.php`）にはフロント対応のコードはありません。
それが読むセッションは、実行のミリ秒前に署名ヘッダーから再構築されたものです。

この PoC が証明することは、各々が受け入れゲート（acceptance gate）で固定されます。

- フロントは訪問者を認証し、**セッションストアを共有せず**に、URL サブツリーをレガシーアプリへ安全に委譲できます。
  バックエンドは、HMAC 署名された `X-Proxy-*` ヘッダーからリクエストごとにアイデンティティを再導出し、
  検証できないものは拒否します。
- ログアウト伝播は **プロトコルではなく構造的（structural）** です。
  権威あるバックエンドセッションが存在しないため、死んだフロントセッションは取り消すべきものを持たず、
  次のプロキシされたリクエストはフロントで跳ね返ります（チェック 11）。
- 全体像は 1 つのコマンドで完結します。`make smoke` → `RESULT: 16/16 passed`。

## アーキテクチャ

```mermaid
flowchart LR
  B["Browser"]
  subgraph FRONT["laravel-front - Laravel 12 - 信頼境界"]
    F1["web グループ: StartSession; ci_session を除外してクッキー暗号化"]
    F2{"front.session ゲート: セッションが user_id を持つか?"}
    F3["LegacyProxyController: hop-by-hop ヘッダー、Host、クライアントの X-Proxy-* ヘッダーを除去"]
    F4["user_id, role, timestamp, METHOD, アップストリームパスを HMAC-SHA256 で署名"]
  end
  subgraph NET["ci3-internal ネットワーク - internal: true、ホストやインターネットへのルートなし"]
    R1["legacy-ci3 - CodeIgniter 3.1.13 - ポート公開なし"]
    R2["Proxy_auth フック: ヘッダー欠落時は 401、HMAC または TTL 失敗時は 403"]
    R3["検証済みヘッダーから CI3 セッションを再構築し、そのままの画面を提供"]
  end
  LOGIN["302 へ /login - リクエストはフロントを出ない"]
  B -->|"GET /legacy/orders"| F1
  F1 --> F2
  F2 -->|"no"| LOGIN
  F2 -->|"yes"| F3 --> F4
  F4 -->|"署名済みリクエスト"| R1 --> R2 --> R3
  R3 -->|"レスポンス、raw ci_session クッキーはそのまま通過"| B
```

信頼境界はフロントです。`X-Proxy-*` と `X-Forwarded-Host` を書くのはフロントだけであり、
バックエンドに到達するものはフロント経由のみです（チェック 4; バックエンドのコンテナ IP は到達不能です）。

## 要件

- **podman + podman-compose のみ**（このホストには `docker` バイナリは存在しません。podman 5.7.0 で確認済みです）。
- ホスト PHP や composer は不可です（ホスト PHP 8.5.4 は mbstring/curl/dom/xml を欠きます）。
  両フレームワークはイメージ内でビルドします（`composer create-project` ステージ / GitHub テラボール `ADD`+`tar`）。
  何もバインドマウントしません。

## クイックスタート

```bash
cp .env.example .env   # 任意: compose.yaml は同じデフォルトを保持しています
make up                # podman-compose up -d --build --force-recreate（最初の実行は base イメージを引きます）
# Makefile の完全なターゲット集合: build, up, down, logs, smoke, auth-check, auth-check-session
```

フロントを別のホストポートで公開したい場合は `FRONT_HTTP_PORT`（デフォルト `8000`）を設定するだけです。例:
`FRONT_HTTP_PORT=8081 make up`。レガシー側の `base_url()` もこのポートに自動で追従します（`PROXY_PUBLIC_HOST`
は未設定なら `localhost:<FRONT_HTTP_PORT>` に解決され、値を明示すればそちらが優先されます）。

| URL | 内容 |
|---|---|
| `http://localhost:8000/` | Laravel フロントのランディングページ |
| `http://localhost:8000/login` | DB なしログイン — `alice / poc-alice`（管理者）、`bob / poc-bob`（スタッフ） |
| `http://localhost:8000/dashboard` | フロント自身のアイデンティティ画面 |
| `http://localhost:8000/legacy/` | ストック CI3 ウェルカムページ — 設計上公開（フックバイパスの注記参照） |
| `http://localhost:8000/legacy/orders` | 保護されたレガシー画面: リクエストごとにアイデンティティを再構築 |

## 実行と検証

実際の `make smoke` 出力を verbatim に貼り付けました（チェック 14 の `ci_session` 値は secrets policy に基づいて
マスクされています。チェックは raw 40-hex CI3 id と `samesite=lax` をアサートしています。
チェック 1 はこの共有 podman ホストのすべてのコンテナを列挙しますが、この貼り付けでは PoC と無関係なものは省略しています）。

```text
PASS [1] both containers running observed=legacy-ci3 laravel-front
PASS [2] GET / on the front is 200 observed=200
PASS [3] GET /legacy/ body has 'Welcome to CodeIgniter' observed=matches=2
PASS [4] back unpublished, front loopback-only on 8000 observed=laravel-front 127.0.0.1:8000->80/tcp | legacy-ci3 80/tcp
PASS [5] CI_VERSION in the back container observed=	const CI_VERSION = '3.1.13';
PASS [6] GET /legacy/orders unauthenticated is 302 observed=302
PASS [7] POST /login as alice is 302 + laravel-session in jar observed=code=302 jar_matches=1
PASS [8] GET /legacy/orders authenticated rebuilds alice/1/admin stateless observed=code=200 user_id=1,username=alice,role=admin,sync_mode=stateless
PASS [9] same session repeated twice stays 200/user_id=1 observed=try1:code=200,user_id=1 try2:code=200,user_id=1
PASS [10] CI3 base_url uses the host, no backend hostname leak observed=base_url=http://localhost:8000/ leak=0
PASS [11] logout 302 and protected screen 302 again observed=logout=302 after=302
PASS [12] forged signature/replay/role rejected, anonymous rejected (403 403 403 401) observed=badsig=403 replay=403 tamperedrole=403 noheaders=401
PASS [13] rawcookie probe reaches the back through the front observed=statuses=200,200
PASS [14] session mode emits a raw ci_session cookie, then stateless is restored observed=login=302 code=200 sync_mode=session raw_id=yes samesite_lax=yes set_cookie[Set-Cookie: ci_session=<redacted>; expires=Sat, 28 Nov 2026 01:47:56 GMT; Max-Age=7200; path=/; httponly; samesite=lax
PASS [15] spoofed Host not reflected in base_url (200 + localhost:8000 + no evil.example) observed=login=302 code=200 base_url=base_url=http://localhost:8000/ base_ok=yes evil_in_body=no
PASS [16] anonymous /dashboard is 302 to /login, authenticated /dashboard is 200 observed=anon_code=302 location=http://localhost:8000/login login=302 auth_code=200
RESULT: 16/16 passed
```

## ゲートが証明すること

| # | アサート | その意義 |
|---|---|---|
| 1 | 両コンテナが稼働している | トポロジが記述どおり存在する |
| 2 | フロントの `GET /` は 200 を返す | Laravel 自体が健全 |
| 3 | `/legacy/` は空の cookie jar で "Welcome to CodeIgniter" をレンダリングする | ストック `Welcome` controller は `CI_Controller` を拡張するためヘッダーは不要 — フックバイパスの危険は可視のまま保持される |
| 4 | back は `80/tcp` に `0.0.0.0:` マッピングがない; front は `127.0.0.1:8000->80/tcp` を持ち `0.0.0.0:` を含まない | ホストから到達可能なのはフロントだけ。それもこのマシン上に限定される |
| 5 | back container 内の `CI_VERSION = '3.1.13'` | レガシーアプリはスタブではなく本物 |
| 6 | 未認証の `/legacy/orders` は 302 を返す | フロントが署名の前に拒否する |
| 7 | ログインは 302 で、jar に `laravel-session` が入る | フロントのセッションが認証資格である |
| 8 | プロキシされた画面が `user_id=1 username=alice role=admin sync_mode=stateless` を再構築する | projection パターンが end to end で機能する |
| 9 | 同じ jar で 2 回さらにリクエストしても 200 / `user_id=1` が維持される | stateless 再導出はバックエンドのメモリを必要としない |
| 10 | CI3 が `base_url=http://localhost:8000/` をレンダリングし、`legacy-ci3` の漏洩は 0 | X-Forwarded-Host の修正が `base_url()` に達した |
| 11 | ログアウトは 302 です、その後保護された画面は再度 302 | ログアウト伝播は構造的である |
| 12 | badsig/replay/tamperedrole は 403、noheaders は 401、direct to the backend | ガードはバックエンド自身のもので、プロキシのものではない |
| 13 | sentinel `ci_session` がバイト単位でフロントを生存する | Laravel はレガシーークッキーを決して暗号化しない |
| 14 | session mode が raw `ci_session`（`samesite=lax`）を出し、その後 stateless に復元する | contrast モードは機能し、クリーンアップは本物である |
| 15 | spoofed `Host: evil.example` が `base_url()` に決して到達しない | Host ポイズニングの修正は固定されている |
| 16 | 匿名の `/dashboard` は `Location` が `/login` で終わる 302; 認証済みは 200 | ゲートはレガシーマウントだけでなくフロント自身の宣言ルートをカバーする |

## 本 PoC が扱うセキュリティ上の知見

- **Hostヘッダー・ポイズニング（修正済み、回帰テスト実施済み）。** CI 3.1.13は`X-Forwarded-Host`ヘッダーをサポートしていませんが、`forwarded_host.php`がこれを`$_SERVER['HTTP_HOST']`に取り込んでしまうため、クライアントが送信した`Host`ヘッダーが、レガシーな`base_url()`のすべてに混入する恐れがありました。現在はフロントエンド側で、運用者設定のホスト（`PROXY_PUBLIC_HOST`。未設定なら `FRONT_HTTP_PORT` から導いた `localhost:<port>`）のみを送信し、クライアント由来の`Host`ヘッダーは削除するようにしています（詳細は「チェック15」および「詳細解説 §4」を参照）。
- **クライアント由来の`X-Proxy-*`ヘッダーは、フロントエンドが独自のヘッダーを付与する前に削除されます。** そのため、外部から`X-Proxy-Role: admin`といったヘッダーを注入することはできません。「チェック12」では、バックエンド側で実装されている保護機能（偽造・リプレイ攻撃の防止、権限不足時の403エラー、未認証時の401エラーなど）を検証しています。なお、HMACの計算には`user_id|role|timestamp|METHOD|upstream_path`を用い、許容時間幅は-60秒〜+5秒、比較には`hash_equals`を使用しています。
- **フック回避（hook-bypass）のリスクを隠蔽せず、明示的に示しています。** 保護対象は`MY_Controller`を継承したクラスのみであり、標準の`Welcome`コントローラーは（意図的に）空のセッション状態でアクセス可能にしています（「チェック3」）。実際の移行作業において、保護対象から漏れたコントローラーは、外部からは見えない「認証をバイパスできる穴」となってしまいます。
- **セッションに保存する形式のCSRFトークンは機能しません**（バックエンドのセッションはリクエストごとに破棄されるため）。そのため、`/login`および`/logout`エンドポイントでは、フロントエンド側の`CrossOriginGuard`がその代替として機能します（§3を参照）。
- **本READMEの作成中にゲート（保護機構）の不備が見つかりましたが、修正および固定（固定バージョン化）を行いました。** 以前は`EnsureFrontSession`がレガシーなパスにしか一致していなかったため、`GET /dashboard`に付与された`front.session`が機能していませんでした。その結果、未認証のアクセスであってもフロントエンド側のダッシュボードが表示され、ユーザー情報欄が空のままになってしまう事象が確認されました（HTTP 200 OKで応答）。現在は、このミドルウェアが適用されるすべての非レガシーなルートに対して無条件で保護が適用されるようになり、レガシーなパスについては引き続き`protected_legacy_paths`の設定に従うようになっています。両方の要素（anon 302→`/login` および session 200）は、チェック16によって固定されている。

## デザイン決定の概要

| 決定 | 選択 | 理由（deep dive） |
|---|---|---|
| identity transport | HMAC 署名済み `X-Proxy-*` ヘッダー | バックエンドが自ら検証; 共有セッションストアなし → [deep dive](docs/architecture.md#the-stack-as-built) |
| backend session | stateless projection、毎リクエスト再構築; ログアウト = フロントが署名停止、取り消しエンドポイントなし | structural propagation、trust stays one-way → [§1](docs/architecture.md#1-logout-propagation--4-candidate-mechanisms-compared) |
| CSRF | `CrossOriginGuard`: same-origin `Origin`/`Referer` または `X-Requested-With`、state-changing verbs のみ | session-stored token は構造的に利用不可能 → [§3](docs/architecture.md#3-csrf-without-a-session-stored-token) |
| host header | operator 宣言の `PROXY_PUBLIC_HOST`（未設定時は `FRONT_HTTP_PORT` から導出）、決してクライアント導出なし | CI3 は `X-Forwarded-Host` を `base_url()` に取り込む → [§4](docs/architecture.md#4-verified-platform-facts-vs-common-assumptions) |
| CI3 session driver | `files` | 3.1.13 には `cookies` driver が存在しない → [§4](docs/architecture.md#4-verified-platform-facts-vs-common-assumptions) |
| front session cookie | `laravel-session`（ハイフン） | Laravel 11+ の slug、`laravel_session` ではない → [§4](docs/architecture.md#4-verified-platform-facts-vs-common-assumptions) |
| framework vendoring | build-time、イメージ内 | repo は framework-free のまま; Windows バインドマウント所有権の罠 → [the stack as built](docs/architecture.md#the-stack-as-built) |

## 制限事項 - 素直に述べる

- **`http://localhost/` は（PoCではなく）ディストリビューションのページです。** WSL が動作している Windows では、起動時に有効化されるディストリビューションの `apache2` が `:80` ポートで「Apache2 Ubuntu Default Page」を返します。PoCのランディングページは、デフォルトで `http://localhost:8000/` に設定されています。`FRONT_HTTP_PORT` を使用してPoCのポートを `8000` 以外に変更するか（レガシー側の `base_url()` はそのポートへ自動追従します）、あるいは `:80` を使用したい場合は `apache2` を無効にしてください。
- **ゲートは「ルート単位」で適用されるものであり、「デフォルト拒否（default-deny）」ではありません。** `routes/web.php:18` で `front.session` ミドルウェアが適用されていますが、元の `EnsureFrontSession` はレガシーパスに対してのみリダイレクトを行っていました。そのため、修正前は、認証されていないユーザーが `GET /dashboard` にアクセスしても（ログイン状態ではないにもかかわらず）「ログイン済み」とみなされる（HTTP 200を返す）状態でした。これを修正し、レガシーパス以外のルートにこのミドルウェアが適用されている場合は、無条件でアクセスを制限するようにしました。また、双方向の検証も行われます。ここから得られる教訓として、`front.session` を伴わずに登録された「新しい」フロントエンドルートは、設計上「公開」扱いとなります。つまり、各画面ごとに明示的にアクセス制限を適用（オプトイン）する必要があります。
- `laravel-app/config/auth_poc.php` 内の**ユーザー情報が平文で記述されている**点についてですが、これは公開ポートを `127.0.0.1`（ループバック）にのみバインドしているため許容されるものです（チェック 4 がこの事実を固定しています）。ログイン画面は他のマシンから到達できる位置には出ません。ただし、コードの検証という観点から、比較処理には `hash_equals` を使用しています。
- **単一の静的な共有シークレット (`PROXY_SHARED_SECRET`) が、信頼境界のすべてを担っています。** キーのローテーションやキーIDの仕組みはなく、もしこのシークレットが漏洩すれば、任意のパスに対して任意のユーザーになりすますことが可能になります。また、TTL（有効期間）の許容範囲が「−60秒〜＋5秒」であるため、**システム時刻が正確に同期されていること**が、正しく動作するための前提条件となります。
- バックエンドがホストから直接アクセスできないのは、ポートマッピングが設定されておらず、かつネットワークが `internal: true` になっているためです。これはコード上の仕様ではなく、デプロイ環境における構成上の約束事です。
- `CrossOriginGuard` はホスト名のみを比較対象としており（スキームやポートは含まれません）、これは通常のHTTP環境では十分ですが、TLS環境下ではより厳格なチェックが必要です。セキュリティ監査ではありません。レート制限、セキュリティヘッダー、「Secure」クッキーフラグといった対策は含まれていません。
  16項目のチェックは、特定の挙動の存在を確認するものであり、それ以外の問題が存在しないことを保証するものではありません。
- コンテナイメージには、使用されていない `database/database.sqlite` が含まれています（機能しておらず、セッション行数も0件であることを確認済み。実際のセッションドライバーは `file` です）。既知の不要な残存物ですが、そのまま残されています。

## シークレットに関するルール

`compose.yaml` と `.env.example` に設定されている `PROXY_SHARED_SECRET=poc-super-secret-change-me` は、PoC（概念実証）のためのデフォルトの値です。この値を使うと、スタックをすぐに起動できます。**本番環境にデプロイする前に、必ずこの値を変えてください。** なお、セッション用トークン（`laravel-session`、`ci_session`）については、このリポジトリのドキュメントには一切書いてありません。

## さらに読む

Deep dive — logout-mechanism comparison、projection side effects、the CSRF argument、platform facts:
[`docs/architecture.md`](docs/architecture.md)。

