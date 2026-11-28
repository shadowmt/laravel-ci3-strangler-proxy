<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * 保護対象のレガシー画面。
 *
 * MY_Controller を継承するため、index() の実行前に Proxy_auth::sync() が署名付きの証明を検証し、
 * セッションを再構築済みである。このクラスには、フロントやHMAC、読み取るセッションが直前にヘッダーから
 * 組み立てられたものであることに関する記述はない。既存画面を変更せずに済むことが、プロジェクション・パターンの要点。
 */
class Orders extends MY_Controller
{
	public function __construct()
	{
		parent::__construct();

		// base_url() は url ヘルパーにある。P0のデフォルトautoload一覧を変更せずに済むよう、全体ではなくここでロードする。
		$this->load->helper('url');
	}

	public function index()
	{
		$this->load->view('orders', array(
			'identity' => $this->identity(),
			'evidence' => (array) $this->session->userdata('proxy_evidence'),
			'base_url' => base_url()
		));
	}
}
