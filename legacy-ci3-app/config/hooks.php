<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/*
 * 認証の垂直スライスで使用するフック定義。
 *
 * パスに関する注意：CI 3 はフックの*定義*を application/config/hooks.php から読み込む
 * （system/core/Hooks.php が APPPATH.'config/hooks.php' をロード）。フックの*クラスファイル*は、
 * 下記の filepath/filename の組み合わせ、つまり application/libraries/Proxy_auth.php から読み込む。
 * application/hooks.php に置いたファイルは読み込まれない。
 *
 * $config['enable_hooks'] が TRUE の場合にのみ、これらの定義が有効になる。Dockerfile の sed 処理で
 * ビルド時に有効化されていることを検証する。
 */

// base_url()/site_url() がバックコンテナーのプライベートアドレスではなく、フロントのホストを出力するようにする。
$hook['pre_system'] = array(
	'class' => 'Proxy_auth',
	'function' => 'adopt_base_url',
	'filename' => 'Proxy_auth.php',
	'filepath' => 'libraries'
);

// プロジェクション：画面のメソッドが実行される前に、署名付きヘッダーからセッションを再構築する。
$hook['post_controller_constructor'] = array(
	'class' => 'Proxy_auth',
	'function' => 'sync',
	'filename' => 'Proxy_auth.php',
	'filepath' => 'libraries'
);
