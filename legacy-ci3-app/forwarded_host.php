<?php
/**
 * フロントの X-Forwarded-Host を $_SERVER['HTTP_HOST'] の値として信頼する。
 *
 * このコンテナーにはLaravelフロントからのみ到達できる。ホスト側にポートを公開せず、内部の ci3-internal
 * ネットワーク上にあるため、Apacheから見えるアドレスはコンテナー自身のプライベートアドレスとなる。
 * HTTP_HOST から絶対URLを生成するレガシーコードや、CodeIgniter の base_url() 自動判定は、何もしなければ
 * ブラウザーから到達できないアドレスを返してしまう。
 *
 * このファイルは index.php から system/core/CodeIgniter.php より前に require() される。
 * フレームワークがこれらの値を読み込む前に設定できる唯一のタイミングである。
 *
 * 適用範囲はホスト名の補正のみ。これは認証境界ではない。認証境界は Proxy_auth が検証する
 * X-Proxy-* ヘッダーのHMAC署名である。X-Forwarded-Host を偽装されても、生成URLに含まれるホスト文字列が
 * 変わるだけであり、下記の許可文字パターンによってその値が無害な文字列に制限される。
 */
// 信頼の前提：このコンテナーはポートを公開せず、接続相手はフロントだけである。フロントはクライアントの Host ではなく PROXY_PUBLIC_HOST から値を設定するため、信頼できる。
if (isset($_SERVER['HTTP_X_FORWARDED_HOST']) && $_SERVER['HTTP_X_FORWARDED_HOST'] !== '')
{
	// プロキシチェーンではクライアント側のホストが先頭になる。このPoCのチェーンは1ホップ。
	$forwarded_host = trim(explode(',', $_SERVER['HTTP_X_FORWARDED_HOST'])[0]);

	if ($forwarded_host !== '' && preg_match('/^[A-Za-z0-9.\-:]+$/', $forwarded_host) === 1)
	{
		$_SERVER['HTTP_HOST'] = $forwarded_host;
	}

	unset($forwarded_host);
}
