<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/*
 * 保護対象のレガシー画面。
 *
 * 以下の情報はすべてCI3のセッションAPIから取得する。$identity は MY_Controller::identity() の戻り値であり、
 * 内部では $this->session->userdata() を使う。つまり、このビューは読み取るセッションが今回のリクエストで
 * 署名付きヘッダーから組み立てられたことを意識せずに動作する。
 *
 * 証跡ブロックはPoCの計測情報であり、Proxy_auth::sync() がセッションに書き込む。受け入れテストで、
 * バックエンドが実際に検証した内容と署名の再計算に使ったパスを確認できる。secret_len が示すのは長さだけで、
 * シークレット自体は表示しない。
 */
?>
<!DOCTYPE html>
<html lang="en">
<head>
	<meta charset="utf-8">
	<title>Legacy orders screen</title>
</head>
<body>
<h1>Legacy orders screen (CodeIgniter 3, protected by MY_Controller)</h1>

<pre>
user_id=<?php echo html_escape($identity['user_id']); ?>

username=<?php echo html_escape($identity['username']); ?>

role=<?php echo html_escape($identity['role']); ?>

sync_mode=<?php echo html_escape($evidence['sync_mode']); ?>

signature_verified=<?php echo html_escape($evidence['signature_ok']); ?>

upstream_path=<?php echo html_escape($evidence['upstream_path']); ?>

timestamp_age_seconds=<?php echo html_escape($evidence['timestamp_age']); ?>

secret_len=<?php echo html_escape($evidence['secret_len']); ?>

ci_session_received=<?php echo $evidence['ci_session_received'] === '' ? '(none)' : html_escape($evidence['ci_session_received']); ?>

cookie_header=<?php echo $evidence['cookie_header'] === '' ? '(none)' : html_escape($evidence['cookie_header']); ?>

base_url=<?php echo html_escape($base_url); ?>

</pre>

<p><a href="/">Back to the Laravel front</a></p>
</body>
</html>
