<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/*
 * The protected legacy screen.
 *
 * Everything below comes out of the CI3 session API -- $identity is MY_Controller::identity(), which
 * is $this->session->userdata() under another name. That is the demonstration: this view has no idea
 * that the session it reads was assembled from signed headers on this very request.
 *
 * The evidence block is PoC instrumentation, written into the session by Proxy_auth::sync() so the
 * acceptance suite can see what the backend actually verified and from which path it recomputed the
 * signature. secret_len reports a length, never the secret.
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
