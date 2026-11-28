<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Proxy_auth -- Strangler-Fig PoC のバックエンド側（「プロジェクション・パターン」）。
 *
 * application/config/hooks.php で2つのフックとして登録される。
 *
 *   pre_system                    adopt_base_url()  -- base_url() をフロント向けに設定
 *   post_controller_constructor   sync()            -- 署名付きヘッダーからセッションを再構築
 *
 * sync() はコントローラーオブジェクトの生成後、いずれかのメソッドが実行される前に動く。フロントが送る
 * X-Proxy-* ヘッダーから、リクエストのたびにCodeIgniterのセッションを再構築する。このアプリにはログイン処理も
 * パスワードを検証する仕組みもなく、デフォルトの 'stateless' モードではリクエストをまたいで存続するセッションもない。
 * 権限はフロントにあり、このアプリはフロントが保証した情報を投影する。HMACでローカル検証するため、
 * バックエンドがプロキシの言葉をそのまま信頼する必要はない。
 *
 * 単純な代替案（フロントとバックエンドでセッションストアを共有する方式）を採用しなかった理由：
 * バックエンドのCookie自体が認証情報となるため、ログアウトを伝播するには失効用エンドポイントが必要になる。
 * また、両アプリでシリアライズ方式と暗号化方式を一致させる必要があり、フロントのセッションが終わった後も
 * レガシーCookieが有効なまま残る。この方式では、バックエンドのCookieに権限を一切持たせない。
 */
class Proxy_auth
{
	/** 署名対象ヘッダー名 => $_SERVER のキー。 */
	const HEADERS = array(
		'user_id' => 'HTTP_X_PROXY_USER_ID',
		'role' => 'HTTP_X_PROXY_ROLE',
		'timestamp' => 'HTTP_X_PROXY_TIMESTAMP',
		'signature' => 'HTTP_X_PROXY_SIGNATURE'
	);

	/**
	 * 署名の有効期間（秒）。タイムスタンプがローカル時刻より60秒を超えて過去、または5秒を超えて未来の場合は
	 * 署名を拒否する。過去方向の猶予は、取得されたリクエストを再利用できる期間を制限する
	 * （フロントもこれより長期間有効な証明を発行できない）。未来方向の猶予はコンテナー間の時刻ずれを許容するもので、
	 * 有効期間を延ばすものではない。
	 */
	const MAX_PAST = 60;
	const MAX_FUTURE = 5;

	/**
	 * レガシーアプリ独自のユーザーストア。ここではレガシーデータベースの代わり。
	 *
	 * フロントが保証するのは user_id と role のみで、表示名は意図的にペイロードへ含めない。
	 * そのため、名前を表示する画面は従来どおりの情報源から取得できる。フロントが保証したIDがこのテーブルに
	 * 存在しない場合もリクエストを失敗させず、'user-<id>' と表示する。ID情報を保証する責任はフロント側にある。
	 */
	public static $legacy_users = array(1 => 'alice', 2 => 'bob');

	/**
	 * CodeIgniter 3 は X-Forwarded-Host に対応しておらず、base_url='' の場合は $_SERVER['SERVER_ADDR'] から
	 * URLを自動生成する（system/core/Config.php:89-111）。ここではバックコンテナーのプライベートアドレスとなり、
	 * ブラウザーから到達できない。index.php（ビルド時に修正済み）はフロントの X-Forwarded-Host を
	 * HTTP_HOST にコピーしている。ここでは設定値を固定して処理を完了し、レガシー画面の site_url()/base_url() が
	 * フロント向けURLを出力するようにする。
	 *
	 * この処理は pre_system として実行される。CI_Config の生成後（Hooks 自身のコンストラクターが読み込む）に
	 * 呼び出されるため、ここでの set_item() が画面描画前の最終設定となる。
	 */
	public function adopt_base_url($params = NULL)
	{
		if (empty($_SERVER['HTTP_X_FORWARDED_HOST']))
		{
			return;
		}

		$CFG =& load_class('Config', 'core');
		$scheme = is_https() ? 'https' : 'http';
		$CFG->set_item('base_url', $scheme.'://'.$_SERVER['HTTP_HOST'].'/' );
	}

	/**
	 * 署名付きヘッダーからセッションを再構築する。保護対象画面が実行される前に拒否する。
	 */
	public function sync($params = NULL)
	{
		$CI =& get_instance();

		// フック迂回の危険性 -- このファイルで最も重要な判定。
		// 「このコントローラーが MY_Controller を継承しているか」で保護対象を決める。代わりに CI_Controller を
		// 継承するコントローラー（標準の Welcome は意図的にそのまま）は、ヘッダーを一切要求せずに応答する。
		// 実際の移行では、フロント配下に移すすべての画面で親クラスを変更する必要がある。変更漏れは認証されない
		// 抜け穴となる。Makefile のスモークテストは、その危険性を隠さず可視化する。
		if ( ! is_subclass_of($CI, $CI->config->item('subclass_prefix').'Controller'))
		{
			return;
		}

		$mode = getenv('PROXY_SYNC_MODE');
		$mode = ($mode === FALSE) ? 'stateless' : strtolower($mode);
		$cookie_name = $CI->config->item('sess_cookie_name');

		// (1) リクエストとともに届いたセッション状態をクリアする。
		// 'stateless'：受信した ci_session は参照しない。セッションライブラリの起動前にCookieを削除することで、
		// PHPはこのリクエスト用に新しいセッションを開始する。以前バックエンドが保存した情報は影響せず、
		// ci_session を取得されても攻撃者の利得にはならない。'session' は2つのモードを比較する目的に限り、
		// Cookie（したがってバックエンド自身のセッション記録）を保持する。どちらのモードでも毎回署名を検証する。
		$cookie_seen = isset($_COOKIE[$cookie_name]) ? $_COOKIE[$cookie_name] : '';

		if ($mode !== 'session')
		{
			unset($_COOKIE[$cookie_name]);
		}

		// (2) 保護対象画面では、4つの署名付きヘッダーすべてが必須。
		$asserted = array();

		foreach (self::HEADERS as $field => $server_key)
		{
			if ( ! isset($_SERVER[$server_key]) OR $_SERVER[$server_key] === '')
			{
				$this->_refuse(401, 'missing '.$field.' assertion header');
			}

			$asserted[$field] = (string) $_SERVER[$server_key];
		}

		$secret = getenv('PROXY_SHARED_SECRET');

		if ($secret === FALSE OR $secret === '')
		{
			// 攻撃ではなく設定ミス。未設定のシークレットを「どの署名でも有効」と扱わず、フェイルクローズにする。
			// 401/403の攻撃応答と区別できるよう、500を返す。
			$this->_refuse(500, 'PROXY_SHARED_SECRET is not configured in this container');
		}

		// (3) フロントが署名したペイロードを再計算し、時間差のない方法で比較する。
		// パスには、このコンテナーが受け取った REQUEST_URI をそのまま使う。フロントはプレフィックスを
		// 取り除いたパスに署名するため、バックエンドは /legacy にマウントされていることを知る必要がない。
		// クエリ文字列は署名に含めない。
		$payload = implode('|', array(
			$asserted['user_id'],
			$asserted['role'],
			$asserted['timestamp'],
			isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : '',
			$this->_upstream_path()
		));

		if ( ! hash_equals(hash_hmac('sha256', $payload, $secret), $asserted['signature']))
		{
			$this->_refuse(403, 'signature does not match user_id|role|timestamp|method|path');
		}

		// (4) 有効期間を検証する。署名自体が有効なため、ここで拒否されるのは実際に取得されたリクエストの再利用。
		if ( ! preg_match('/\A[0-9]{1,19}\z/', $asserted['timestamp']))
		{
			$this->_refuse(403, 'timestamp is not a unix second count');
		}

		$timestamp = (int) $asserted['timestamp'];
		$now = time();

		if ($timestamp + self::MAX_PAST < $now OR $timestamp - self::MAX_FUTURE > $now)
		{
			$this->_refuse(403, 'timestamp is older than '.self::MAX_PAST
				.'s or newer than '.self::MAX_FUTURE.'s relative to this container\'s clock');
		}

		// (5) 保証されたID情報をCI3のセッションAPIに投影する。レガシー画面は従来どおり
		// $this->session->userdata('user_id') から値を取得でき、変わるのは情報源だけ。
		// PoC用の計測情報もセッションに格納するため、プローブが別経路を使わなくても画面上でリクエストの
		// 構成情報を確認できる。
		$user_id = (int) $asserted['user_id'];
		$username = isset(self::$legacy_users[$user_id])
			? self::$legacy_users[$user_id]
			: 'user-'.$user_id;

		$CI->load->library('session');
		$CI->session->set_userdata(
			array(
				'user_id' => $user_id,
				'username' => $username,
				'role' => $asserted['role'],
				'proxy_evidence' => array(
					'sync_mode' => $mode,
					'secret_len' => strlen($secret),
					'upstream_path' => $this->_upstream_path(),
					'ci_session_received' => $cookie_seen,
					'cookie_header' => isset($_SERVER['HTTP_COOKIE']) ? $_SERVER['HTTP_COOKIE'] : '',
					'timestamp_age' => $now - $timestamp,
					'signature_ok' => 'yes'
				)
			)
		);
	}

	/**
	 * クエリ文字列を除いた、バックエンドが実際に受け取ったパス。
	 *
	 * Apache のリライト（.htaccess -> index.php/<uri>）は PATH_INFO を変更するが、REQUEST_URI は変更しない。
	 * そのため、ここでの再計算値はフロントが署名したパスと一致する。
	 */
	protected function _upstream_path()
	{
		$uri = isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/';
		$pos = strpos($uri, '?');
		$path = ($pos === FALSE) ? $uri : substr($uri, 0, $pos);

		return ($path === '' OR $path === FALSE) ? '/' : $path;
	}

	/**
	 * リクエストを拒否して処理を停止する。保護対象画面の内容は出力されない。
	 * PoCで失敗モードを確認できるよう、どの検査に失敗したかは理由に含めるが、ヘッダー値、期待される署名、
	 * シークレットを再表示することはない。
	 */
	protected function _refuse($status, $reason)
	{
		set_status_header($status);
		header('Content-Type: text/plain; charset=UTF-8');
		echo 'legacy backend refused the request: '.$reason."\n";
		exit;
	}
}
