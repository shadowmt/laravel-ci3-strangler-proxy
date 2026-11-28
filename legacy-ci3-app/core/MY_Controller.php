<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * MY_Controller -- このPoCで保護対象を示す基底クラス。
 *
 * Proxy_auth::sync() は「このコントローラーが MY_Controller を継承しているか」を調べて、リクエストに
 * フロントからの証明が必要か判断する。この1行が仕組みであると同時に危険性でもある。画面ごとに保護を選択するため、
 * CI_Controller を継承したままのコントローラーはヘッダーなしで応答する。標準の Welcome コントローラーは意図的に
 * そのままにしてあり、Makefile のスモークテストでセッションもヘッダーもない /legacy/ が200になることを検証する。
 * 実際の移行では、画面を1つずつこの基底クラス配下に移し、移行漏れがないか確認する必要がある。
 */
class MY_Controller extends CI_Controller
{
	/**
	 * コンストラクターでは意図的にセッションライブラリをロードしない。
	 *
	 * セッションは、このコンストラクターの後に実行される post_controller_constructor フック内で
	 * Proxy_auth::sync() が開始する。ここでセッションを開始すると、PHPが最初に受信した ci_session Cookie の
	 * セッションを復元してしまう。それはプロジェクション・パターンで無視する設計の状態そのものであり、
	 * セッションをゼロから再構築できなくなる。
	 */
	public function __construct()
	{
		parent::__construct();
	}

	/**
	 * 投影されたID情報を名前付きで取得するアクセサー。
	 *
	 * CI3のセッションAPIだけを使って値を読み取ることが重要。背後の情報が各リクエストで署名付きヘッダーから
	 * 再構築されるようになっても、レガシー画面では $this->session->userdata() を変更せず使い続けられる。
	 */
	protected function identity()
	{
		return array(
			'user_id' => $this->session->userdata('user_id'),
			'username' => $this->session->userdata('username'),
			'role' => $this->session->userdata('role')
		);
	}
}
