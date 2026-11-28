<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * 標準のCodeIgniter 3トップページ。配布時のまま変更せず、意図的に公開している。
 *
 * これはPoCで意図的に可視化している「フック迂回の危険性」。Proxy_auth::sync() がセッションを再構築するのは
 * MY_Controller を継承するコントローラーのみ。このコントローラーは CI_Controller を継承するため、
 * post_controller_constructor フックはすぐに戻り、X-Proxy-* ヘッダーも署名もフロントセッションもない状態で
 * ページが返される。ランディングページなら問題ないが、ユーザーデータを表示する画面では危険であり、外部からは
 * その違いを見分けられない。「フロントからしか到達できない」ことは、画面ごとの保護の代わりにはならない。
 *
 * スモークテストに関する注意：`make smoke`（チェック3）では、Cookie jar が空でも /legacy/ にアクセスでき
 * （200 + "Welcome to CodeIgniter"）、このページが引き続き公開されることを検証する。問題点をないものとせず、
 * テストスイートで明示している。
 */
class Welcome extends CI_Controller {

	/**
	 * このコントローラーのインデックスページ。
	 *
	 * 次のURLに対応する。
	 * 		http://example.com/index.php/welcome
	 *	- または -
	 * 		http://example.com/index.php/welcome/index
	 *	- または -
	 * config/routes.php でこのコントローラーがデフォルトに設定されているため、
	 * http://example.com/ で表示される。
	 * @see https://codeigniter.com/userguide3/general/urls.html
	 */
	public function index()
	{
		$this->load->view('welcome_message');
	}
}
