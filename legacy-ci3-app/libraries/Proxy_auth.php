<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Proxy_auth -- the backend half of the Strangler-Fig PoC (the "projection pattern").
 *
 * Installed as two hooks (application/config/hooks.php):
 *
 *   pre_system                    adopt_base_url()  -- make base_url() front-facing
 *   post_controller_constructor   sync()            -- rebuild the session from signed headers
 *
 * sync() runs after the controller object exists and before any of its methods do. It rebuilds the
 * CodeIgniter session from the X-Proxy-* headers the front sends, on EVERY request. There is no
 * login here, nothing to authenticate a password against, and in the default 'stateless' mode no
 * session that survives a request: authority lives in the front, and this application is a
 * projection of whatever the front vouches for -- verified locally by HMAC, so the backend never has
 * to take the proxy's word for it.
 *
 * Why the naive alternative (share one session store between front and backend) was rejected: it
 * makes the backend's cookie the credential, so logout cannot be propagated without a revoke
 * endpoint, both apps need to agree on serialization/encryption, and the legacy cookie outlives the
 * front session that authorized it. Here the backend cookie carries no authority at all.
 */
class Proxy_auth
{
	/** Signed header name => $_SERVER key. */
	const HEADERS = array(
		'user_id' => 'HTTP_X_PROXY_USER_ID',
		'role' => 'HTTP_X_PROXY_ROLE',
		'timestamp' => 'HTTP_X_PROXY_TIMESTAMP',
		'signature' => 'HTTP_X_PROXY_SIGNATURE'
	);

	/**
	 * Signature lifetime in seconds. A signature is refused once its timestamp is more than 60
	 * seconds behind the local clock or more than 5 seconds ahead of it. The past window bounds how
	 * long a captured request stays replayable (the front cannot issue a longer-lived assertion);
	 * the future window is clock-skew tolerance between the two containers, never extra lifetime.
	 */
	const MAX_PAST = 60;
	const MAX_FUTURE = 5;

	/**
	 * The legacy app's own user store, standing in for the legacy database.
	 *
	 * The front vouches for user_id and role only -- the payload deliberately carries no display
	 * name -- so a screen that prints a name still gets it from where it always did. An id the front
	 * asserts that this table does not know renders as 'user-<id>' instead of failing the request:
	 * the identity assertion is the front's, not ours.
	 */
	public static $legacy_users = array(1 => 'alice', 2 => 'bob');

	/**
	 * CodeIgniter 3 has no X-Forwarded-Host support, and with base_url='' its auto-detection builds
	 * the URL from $_SERVER['SERVER_ADDR'] (system/core/Config.php:89-111), which here is the back
	 * container's private address -- never reachable by the browser. index.php (patched at build
	 * time) has already copied the front's X-Forwarded-Host into HTTP_HOST; this finishes the job by
	 * pinning the config item, so site_url()/base_url() in legacy screens emit front-facing URLs.
	 *
	 * This runs as pre_system, which fires after CI_Config is constructed (Hooks' own constructor
	 * loads it), so set_item() here is the last word before any screen renders.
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
	 * Rebuild the session from the signed headers. Refuses before a protected screen can run.
	 */
	public function sync($params = NULL)
	{
		$CI =& get_instance();

		// HOOK BYPASS HAZARD -- the single most important line in this file.
		// Protection is keyed on "this controller extends MY_Controller". A controller that extends
		// CI_Controller instead (the stock Welcome is left that way on purpose) is served with no
		// headers required at all. In a real migration every screen moved under the front is a screen
		// that has to be re-parented, and each one missed is an unauthenticated hole; the smoke test
		// in the Makefile keeps that gap visible instead of pretending it does not exist.
		if ( ! is_subclass_of($CI, $CI->config->item('subclass_prefix').'Controller'))
		{
			return;
		}

		$mode = getenv('PROXY_SYNC_MODE');
		$mode = ($mode === FALSE) ? 'stateless' : strtolower($mode);
		$cookie_name = $CI->config->item('sess_cookie_name');

		// (1) Clear the session state the request arrived with.
		// 'stateless': the incoming ci_session is not consulted at all. Dropping the cookie before
		// the session library starts makes PHP open a brand-new session for this request, so nothing
		// the backend stored earlier can influence it and a captured ci_session buys an attacker
		// nothing. 'session' keeps the cookie (and therefore the backend's own session record) purely
		// so the two modes can be compared -- the signature is still verified every request either way.
		$cookie_seen = isset($_COOKIE[$cookie_name]) ? $_COOKIE[$cookie_name] : '';

		if ($mode !== 'session')
		{
			unset($_COOKIE[$cookie_name]);
		}

		// (2) The four signed headers are all mandatory for a protected screen.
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
			// Misconfiguration, not an attack: fail closed rather than treating an unset secret as
			// "any signature fits". 500 keeps it distinguishable from the 401/403 attack responses.
			$this->_refuse(500, 'PROXY_SHARED_SECRET is not configured in this container');
		}

		// (3) Recompute the payload the front signed and compare in constant time.
		// The path is taken from REQUEST_URI exactly as this container received it, so the backend
		// never needs to know that the front mounted it under /legacy: the front signs the stripped
		// path and this is the stripped path. Query string is excluded from the signature.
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

		// (4) Freshness. The signature is valid, so this is a replay of a real captured request.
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

		// (5) Project the assertion onto the CI3 session API. Legacy screens keep reading
		// $this->session->userdata('user_id') exactly as they always did; only the source changed.
		// The PoC instrumentation rides along in the session so a screen can show what the request
		// was built from without the probe needing a second channel.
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
	 * Path the backend actually received, query string stripped.
	 *
	 * Apache's rewrite (.htaccess -> index.php/<uri>) changes PATH_INFO but leaves REQUEST_URI
	 * alone, which is what makes this recomputation match what the front signed.
	 */
	protected function _upstream_path()
	{
		$uri = isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/';
		$pos = strpos($uri, '?');
		$path = ($pos === FALSE) ? $uri : substr($uri, 0, $pos);

		return ($path === '' OR $path === FALSE) ? '/' : $path;
	}

	/**
	 * Refuse the request and stop: no protected screen output is produced.
	 * The reason names which check failed (that is what makes the failure modes observable in a PoC)
	 * but never repeats a header value, the expected signature, or the secret.
	 */
	protected function _refuse($status, $reason)
	{
		set_status_header($status);
		header('Content-Type: text/plain; charset=UTF-8');
		echo 'legacy backend refused the request: '.$reason."\n";
		exit;
	}
}
